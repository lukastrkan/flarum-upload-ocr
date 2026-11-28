<?php

/**
 * Runs inside the flarum container (see run.sh). Uploads attachments through the real
 * API, runs the indexer against the stub Ollama, then checks search results and the
 * permission rules. Exits non-zero on the first failed check.
 */

const API = 'http://localhost:8888/api';
const ADMIN = 'Token e2e-ocr-key; userId=1';

$pdo = new PDO('mysql:host=mariadb;dbname=flarum;charset=utf8mb4', 'flarum', 'flarum', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

function check(bool $ok, string $what): void
{
    echo ($ok ? '  ok   ' : '  FAIL ').$what."\n";
    $ok || exit(1);
}

function api(string $method, string $path, ?string $auth, mixed $body = null): array
{
    $ch = curl_init(API.$path);
    $headers = $auth ? ["Authorization: $auth"] : [];
    if (is_array($body) && isset($body['files[]'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    } elseif ($body !== null) {
        $headers[] = 'Content-Type: application/vnd.api+json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true]);
    $raw = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($status >= 400) {
        fwrite(STDERR, "$method $path -> $status\n$raw\n");
        exit(1);
    }

    return json_decode($raw, true) ?? [];
}

/** HTTP status only, for requests that are expected to fail. */
function status(string $method, string $path, ?string $auth): int
{
    $ch = curl_init(API.$path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $auth ? ["Authorization: $auth"] : [], CURLOPT_RETURNTRANSFER => true]);
    curl_exec($ch);

    return curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
}

function search(string $q, ?string $auth): array
{
    $result = api('GET', '/discussions?filter[q]='.urlencode($q), $auth);

    return array_map(fn ($d) => $d['attributes']['title'], $result['data'] ?? []);
}

/** Two-page PDF: page 1 has a real text layer, page 2 is empty (stands in for a scan). */
function pdf(): string
{
    $text = 'BT /F1 18 Tf 72 720 Td (kocourfaktura textova vrstva) Tj ET';
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R 4 0 R] /Count 2 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 5 0 R /Resources << /Font << /F1 6 0 R >> >> >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>',
        '<< /Length '.strlen($text)." >>\nstream\n$text\nendstream",
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
    ];
    $out = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $i => $object) {
        $offsets[] = strlen($out);
        $out .= ($i + 1)." 0 obj\n$object\nendobj\n";
    }
    $xref = strlen($out);
    $out .= 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
    foreach ($offsets as $offset) {
        $out .= sprintf("%010d 00000 n \n", $offset);
    }

    return $out.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
}

function upload(string $path, string $mime): array
{
    $result = api('POST', '/fof/upload', ADMIN, ['files[]' => new CURLFile($path, $mime, basename($path))]);

    return [$result['data'][0]['id'], $result['data'][0]['attributes']['bbcode']];
}

/** @return array{int, int} discussion ID, first post ID */
function discussion(string $title, string $content): array
{
    $result = api('POST', '/discussions', ADMIN, ['data' => [
        'type' => 'discussions',
        'attributes' => ['title' => $title, 'content' => $content],
        'relationships' => ['tags' => ['data' => [['type' => 'tags', 'id' => '1']]]],
    ]]);

    return [(int) $result['data']['id'], (int) $result['data']['relationships']['firstPost']['data']['id']];
}

function sameSet(array $a, array $b): bool
{
    sort($a);
    sort($b);

    return $a === $b;
}

/** Search and permission rules; must hold on both the Manticore and the database path. */
function searchSuite(PDO $pdo): void
{
    check(search('kocourfaktura', ADMIN) === ['Diskuze s PDF'], 'admin finds PDF text layer');
    check(sameSet(search('slonodokument', ADMIN), ['Diskuze s fotkou', 'Diskuze s PDF']), 'admin finds OCR text in both');
    check(search('obří', ADMIN) === ['Diskuze s obří fotkou'], 'title search still works');
    check(search('localhost', ADMIN) === [] || !MANTICORE, 'BBCode attributes (URLs, uuids) are not indexed');
    check(search('smlouva.pdf', ADMIN) === ['Diskuze s PDF'], 'file name between tags is searchable');

    setPermission($pdo, GUESTS, 'fof-upload.download', true);
    check(search('kocourfaktura', null) === ['Diskuze s PDF'], 'guest with download permission finds attachment text');

    setPermission($pdo, GUESTS, 'fof-upload.download', false);
    check(search('kocourfaktura', null) === [], 'guest without download permission does not');
    check(search('Příloha', null) === ['Diskuze s PDF'], '...but still finds the post text itself');

    setPermission($pdo, GUESTS, 'fof-upload.download', true);
    $pdo->exec('UPDATE tags SET is_restricted = 1 WHERE id = 1');
    setPermission($pdo, GUESTS, 'tag1.viewForum', true);
    check(search('Příloha', null) === ['Diskuze s PDF'], 'guest still sees discussions in the restricted tag');
    check(search('kocourfaktura', null) === [], 'restricted tag without tag1.fof-upload.download hides attachment text');
    setPermission($pdo, GUESTS, 'tag1.fof-upload.download', true);
    check(search('kocourfaktura', null) === ['Diskuze s PDF'], '...and granting it per tag shows it again');

    $pdo->exec('UPDATE tags SET is_restricted = 0 WHERE id = 1');
    setPermission($pdo, GUESTS, 'tag1.viewForum', false);
    setPermission($pdo, GUESTS, 'tag1.fof-upload.download', false);
    setPermission($pdo, GUESTS, 'fof-upload.download', false);
}

function flarum(string $command): string
{
    exec("su-exec \$UID:\$GID php /flarum/app/flarum $command 2>&1", $output, $code);
    $code === 0 || fwrite(STDERR, implode("\n", array_slice($output, 0, 5))."\n");
    check($code === 0, "flarum $command exits 0");

    return implode("\n", $output);
}

function setPermission(PDO $pdo, int $group, string $permission, bool $granted): void
{
    $pdo->prepare('DELETE FROM group_permission WHERE group_id = ? AND permission = ?')->execute([$group, $permission]);
    if ($granted) {
        $pdo->prepare('INSERT INTO group_permission (group_id, permission) VALUES (?, ?)')->execute([$group, $permission]);
    }
}

function index(): string
{
    return flarum('upload-ocr:index');
}

const GUESTS = 2;
const STATE = '/tmp/e2e-state.json';
$mode = $argv[1] ?? 'setup';
define('MANTICORE', $mode !== 'fallback');

if ($mode === 'fallback') {
    echo "search, Manticore down (database fallback)\n";
    searchSuite($pdo);
    check(search('kontrol', ADMIN) === [] && search('kontrole', ADMIN) === ['Nájem bytu'], 'exact words only on the database path (proves the fallback ran)');
    echo "all checks passed\n";
    exit;
}

if ($mode === 'changes') {
    ['pdfId' => $pdfId, 'pdfCode' => $pdfCode, 'najem' => [$najemId, $najemPost]] = json_decode(file_get_contents(STATE), true);
    echo "index updates (Manticore)\n";

    api('PATCH', "/posts/$najemPost", ADMIN, ['data' => ['type' => 'posts', 'id' => (string) $najemPost, 'attributes' => ['content' => 'Posílám fakturu za opravu kotle']]]);
    check(search('faktury', ADMIN) === ['Nájem bytu'], 'edited post: new text found (inflected)');
    check(search('smlouvy', ADMIN) === ['Diskuze s PDF'], 'edited post: old text gone (only smlouva.pdf left)');

    api('PATCH', "/discussions/$najemId", ADMIN, ['data' => ['type' => 'discussions', 'id' => (string) $najemId, 'attributes' => ['title' => 'Přejmenovaný kotel']]]);
    check(search('prejmenovany', ADMIN) === ['Přejmenovaný kotel'], 'renamed discussion: new title found');

    // A reply reusing the already-OCR'd PDF: searchable at once (no new OCR run).
    [$copyId] = discussion('Kopie PDF', 'Kopie bez přílohy');
    $reply = api('POST', '/posts', ADMIN, ['data' => [
        'type' => 'posts',
        'attributes' => ['content' => "Znovu:\n$pdfCode"],
        'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => (string) $copyId]]],
    ]]);
    check(sameSet(search('kocourfaktura', ADMIN), ['Diskuze s PDF', 'Kopie PDF']), 'already-OCR\'d file in a new reply is searchable at once');

    api('PATCH', "/posts/{$reply['data']['id']}", ADMIN, ['data' => ['type' => 'posts', 'id' => $reply['data']['id'], 'attributes' => ['isHidden' => true]]]);
    setPermission($pdo, GUESTS, 'fof-upload.download', true);
    check(search('kocourfaktura', null) === ['Diskuze s PDF'], 'guest does not find text through a hidden reply');
    setPermission($pdo, GUESTS, 'fof-upload.download', false);

    flarum('upload-ocr:search-rebuild');
    check(search('faktury', ADMIN) === ['Přejmenovaný kotel'] && search('kocourfaktura', ADMIN) !== [], 'search-rebuild restores the same results');

    check(!str_contains(flarum('upload-ocr:search-rebuild --if-missing'), 'Rebuilt'), '--if-missing does nothing while the tables exist');
    // Manticore restarted without storage (emptyDir): tables gone.
    $manticore = new PDO('mysql:host=manticore;port=9306');
    $manticore->exec('DROP TABLE flarum_posts');
    $manticore->exec('DROP TABLE flarum_attachments');
    check(str_contains(flarum('upload-ocr:search-rebuild --if-missing'), 'Rebuilt'), '--if-missing rebuilds lost tables');
    check(search('faktury', ADMIN) === ['Přejmenovaný kotel'], '...and search works again');

    $uuid = $pdo->query("SELECT uuid FROM fof_upload_files WHERE id = $pdfId")->fetchColumn();
    api('DELETE', "/fof/upload/delete/$uuid", ADMIN);
    check((int) $pdo->query("SELECT COUNT(*) FROM upload_ocr_texts WHERE file_id = $pdfId")->fetchColumn() === 0, 'deleting the file deletes its text (FK cascade)');
    check(search('kocourfaktura', ADMIN) === [], 'deleted file\'s text no longer matches in Manticore');

    echo "all checks passed\n";
    exit;
}

echo "setup\n";
$pdo->exec("INSERT IGNORE INTO api_keys (`key`, created_at) VALUES ('e2e-ocr-key', NOW())");
$pdo->prepare('REPLACE INTO settings (`key`, `value`) VALUES (?, ?)')->execute(['fof-upload.mimeTypes', json_encode([
    '^image\/(jpeg|png)$' => ['adapter' => 'local', 'template' => 'image-preview'],
    '^application\/pdf$' => ['adapter' => 'local', 'template' => 'file'],
])]);
$pdo->exec('DELETE FROM upload_ocr_texts');

// Before any upload, so the background OCR job has nothing to race the test's own runs for.
// The job runs in the background; the scheduler then calls schedule:finish.
flarum('schedule:finish no-such-event 0');
$scheduled = flarum('schedule:run');
check(str_contains($scheduled, 'upload-ocr:index') && !str_contains($scheduled, 'not defined'), 'schedule:run starts the OCR job without errors');
sleep(3); // let the background job (nothing to do yet) release its lock

file_put_contents('/tmp/smlouva.pdf', pdf());

// 3000x2000 landscape JPEG tagged EXIF Orientation 6 ("rotate 90° clockwise"), as phones
// store portrait shots. Expect a portrait page scaled under ~4.1 MP.
$image = imagecreatetruecolor(3000, 2000);
imagejpeg($image, '/tmp/fotka.jpg');
$exif = "Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0";
$jpeg = file_get_contents('/tmp/fotka.jpg');
file_put_contents('/tmp/fotka.jpg', "\xFF\xD8\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2));
check((exif_read_data('/tmp/fotka.jpg')['Orientation'] ?? null) === 6, 'fixture JPEG carries Orientation 6');

// 600 DPI A4 = 4960x7016 (35 MP): more than GD can decode in 128M.
exec('pdftoppm -r 600 -png -singlefile -f 2 -l 2 /tmp/smlouva.pdf /tmp/obri');

[$pdfId, $pdfCode] = upload('/tmp/smlouva.pdf', 'application/pdf');
[$jpgId, $jpgCode] = upload('/tmp/fotka.jpg', 'image/jpeg');
// fof/upload's own image processing can't take 35 MP in 128M either, so upload a small
// PNG and swap the big one in on disk (e.g. a file uploaded before memory_limit was lowered).
imagepng(imagecreatetruecolor(10, 10), '/tmp/maly.png');
[$bigId, $bigCode] = upload('/tmp/maly.png', 'image/png');
$bigPath = $pdo->query("SELECT path FROM fof_upload_files WHERE id = $bigId")->fetchColumn();
check(copy('/tmp/obri.png', "/flarum/app/public/assets/files/$bigPath"), 'swapped in the 35 MP image');
discussion('Diskuze s PDF', "Příloha:\n$pdfCode");
discussion('Diskuze s fotkou', "Fotka:\n$jpgCode");
discussion('Diskuze s obří fotkou', "Obří:\n$bigCode");
$najem = discussion('Nájem bytu', 'Posílám nájemní smlouvu ke kontrole.');

$linked = (int) $pdo->query("SELECT COUNT(DISTINCT file_id) FROM fof_upload_file_posts WHERE file_id IN ($pdfId, $jpgId, $bigId)")->fetchColumn();
check($linked === 3, 'fof/upload linked all files to their posts');

echo "indexing\n";
$log = index();
echo preg_replace('/^/m', '       ', $log)."\n";

$rows = $pdo->query('SELECT file_id, status, content, error FROM upload_ocr_texts')->fetchAll(PDO::FETCH_UNIQUE);
check(($rows[$pdfId]['status'] ?? null) === 'done', 'PDF indexed: '.($rows[$pdfId]['error'] ?? 'no error'));
check(($rows[$jpgId]['status'] ?? null) === 'done', 'JPEG indexed: '.($rows[$jpgId]['error'] ?? 'no error'));
check(($rows[$bigId]['status'] ?? null) === 'failed' && str_contains($rows[$bigId]['error'], 'PHP_MEMORY_LIMIT'), '35 MP image fails cleanly (no fatal): '.($rows[$bigId]['error'] ?? ''));

$pages = explode("\f", $rows[$pdfId]['content']);
check(count($pages) === 2, 'PDF keeps 2 pages separated by \f');
check(str_contains($pages[0], 'kocourfaktura') && !str_contains($pages[0], 'slonodokument'), 'page 1 comes from the text layer, not OCR');
check((bool) preg_match('/slonodokument 2480x350\d/', $pages[1]), 'page 2 (no text) rendered at 300 DPI and OCR\'d');
check(!str_contains($rows[$pdfId]['content'], '```'), 'code fence stripped');
preg_match('/slonodokument (\d+)x(\d+)/', $rows[$jpgId]['content'], $m);
check($m && $m[1] * $m[2] <= 4_100_000 && abs($m[2] / $m[1] - 1.5) < 0.01, "photo scaled and rotated to portrait ({$m[1]}x{$m[2]})");

$second = index();
check(!str_contains($second, "#$pdfId ") && !str_contains($second, "#$jpgId ") && str_contains($second, "#$bigId "), 'second run retries only the failed file');
index();
$attempts = (int) $pdo->query("SELECT attempts FROM upload_ocr_texts WHERE file_id = $bigId")->fetchColumn();
check($attempts === 3 && !str_contains(index(), "#$bigId "), 'failed file gives up after 3 attempts');

echo "search (Manticore)\n";
searchSuite($pdo);
// "Diskuze s PDF" matches too: its attachment is named smlouva.pdf.
check(sameSet(search('smlouvy', ADMIN), ['Nájem bytu', 'Diskuze s PDF']), 'Czech inflection: "smlouvy" finds "smlouvu" and "smlouva.pdf"');
check(sameSet(search('smlouvě', ADMIN), ['Nájem bytu', 'Diskuze s PDF']), 'Czech inflection: "smlouvě" finds them too');
check(search('najemni smlouva', ADMIN) === ['Nájem bytu'], 'no diacritics, two words');
check(sameSet(search('slonodokumet', ADMIN), ['Diskuze s fotkou', 'Diskuze s PDF']), 'typo tolerance in attachment text');

echo "admin stats\n";
$stats = api('GET', '/upload-ocr/stats', ADMIN);
check($stats['ocr']['files'] == ['eligible' => 3, 'done' => 2, 'retrying' => 0, 'givenUp' => 1, 'pending' => 0], 'file counts: '.json_encode($stats['ocr']['files']));
check($stats['ocr']['configured'] && $stats['ocr']['ollama']['reachable'] && $stats['ocr']['ollama']['modelPulled'] === false, 'Ollama reachable, model reported as not in /api/tags (the stub has none)');
check($stats['ocr']['ocrPages'] === 2 && $stats['ocr']['secondsPerPage'] !== null && $stats['ocr']['slowestSecondsPerPage'] >= $stats['ocr']['secondsPerPage'], 'timing: 2 OCR pages (PDF page 2 + photo)');
check(count($stats['ocr']['failures']) === 1 && $stats['ocr']['failures'][0]['givenUp'] && str_contains($stats['ocr']['failures'][0]['error'], 'PHP_MEMORY_LIMIT'), 'the given-up file is listed with its error');
check($stats['search']['engine'] === 'manticore' && $stats['search']['manticore']['posts'] === 4 && $stats['search']['manticore']['attachments'] === 2, 'Manticore counts: '.json_encode($stats['search']['manticore']));
check($stats['scheduler']['lastRunAt'] !== null, 'scheduler last run is known');
check(status('GET', '/upload-ocr/stats', null) >= 400 && status('POST', '/upload-ocr/retry', null) >= 400, 'stats and retry are admin-only');
check(api('POST', '/upload-ocr/retry', ADMIN)['reset'] === 1, 'retry resets the given-up file');
check(api('GET', '/upload-ocr/stats', ADMIN)['ocr']['files']['pending'] === 1, '...which is pending again');

file_put_contents(STATE, json_encode(['pdfId' => $pdfId, 'pdfCode' => $pdfCode, 'najem' => $najem]));
echo "all checks passed\n";
