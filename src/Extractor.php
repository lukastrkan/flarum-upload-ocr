<?php

namespace LukasTrkan\FlarumUploadOcr;

use FoF\Upload\File;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Turns an uploaded file into plain text, pages separated by "\f".
 *
 * PDFs go through pdftotext first (born-digital pages are free and exact); only pages
 * that come out (nearly) empty, i.e. scans, are rendered and sent to the OCR model.
 */
class Extractor
{
    public const MIME_TYPES = ['application/pdf', 'image/png', 'image/jpeg', 'text/plain', 'text/markdown', 'text/csv'];

    /** A page with fewer visible characters than this is treated as a scan. */
    protected const SCANNED_PAGE_CHARS = 20;

    /** The model card's benchmark image budget (~4.1 MP). Larger photos are scaled down. */
    protected const MAX_PIXELS = 4_100_000;

    /** GD truecolor: 4 bytes per pixel, plus headroom for its own overhead. */
    protected const GD_BYTES_PER_PIXEL = 5;

    public function __construct(
        protected FileReader $reader,
        protected string $ollamaUrl,
        protected string $model,
        protected int $maxOcrPages,
        /** Seconds per page. A dense page can take many minutes on CPU-only Ollama. */
        protected int $timeout = 900,
        protected ?Client $http = null,
    ) {
        $this->ollamaUrl = rtrim($ollamaUrl, '/');
        $this->http ??= new Client();
    }

    /** Pages sent to the model by the last extract() (for timing stats). */
    public int $ocrPages = 0;

    public function extract(File $file): string
    {
        $this->ocrPages = 0;
        $stream = $this->reader->stream($file) ?? throw new RuntimeException('File could not be read from storage.');

        $dir = sys_get_temp_dir().'/upload-ocr-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $path = "$dir/source";

        try {
            $out = fopen($path, 'wb');
            stream_copy_to_stream($stream, $out);
            fclose($out);

            return match (true) {
                $file->type === 'application/pdf' => $this->pdf($path, $dir),
                str_starts_with($file->type, 'image/') => $this->ocr($this->normalizeImage($path, "$dir/image.png")),
                default => mb_scrub((string) file_get_contents($path), 'UTF-8'),
            };
        } finally {
            fclose($stream);
            array_map('unlink', glob("$dir/*"));
            rmdir($dir);
        }
    }

    protected function pdf(string $path, string $dir): string
    {
        $pages = explode("\f", $this->run(['pdftotext', '-enc', 'UTF-8', $path, '-']));
        // pdftotext ends every page with \f, so the last element is always empty.
        array_pop($pages);

        $ocrBudget = $this->maxOcrPages;

        foreach ($pages as $i => $text) {
            if (mb_strlen(preg_replace('/\s+/u', '', $text)) >= self::SCANNED_PAGE_CHARS) {
                continue;
            }
            if ($ocrBudget-- <= 0) {
                break;
            }

            $page = (string) ($i + 1);
            $this->run(['pdftoppm', '-r', '300', '-png', '-singlefile', '-f', $page, '-l', $page, $path, "$dir/page"]);
            $pages[$i] = $this->ocr("$dir/page.png");
        }

        return implode("\f", $pages);
    }

    /**
     * Caps the size and applies the EXIF rotation (phone photos are often stored
     * sideways), then writes a PNG. OCR on a sideways page returns garbage, not an error.
     */
    protected function normalizeImage(string $path, string $target): string
    {
        [$width, $height, $type] = getimagesize($path) ?: throw new RuntimeException('Not a readable image.');
        $pixels = $width * $height;
        $scaledPixels = min($pixels, self::MAX_PIXELS);

        // Running out of memory is a fatal error that would kill the whole run (and
        // retry the same file forever), so refuse up front. PHP 8.5's max_memory_limit
        // stops us from simply raising memory_limit here.
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        $needed = ($pixels + $scaledPixels) * self::GD_BYTES_PER_PIXEL;
        if ($limit > 0 && memory_get_usage() + $needed > $limit) {
            throw new RuntimeException(sprintf('Image %dx%d needs ~%d MB to decode; raise PHP_MEMORY_LIMIT.', $width, $height, $needed >> 20));
        }

        $image = match ($type) {
            IMAGETYPE_PNG => imagecreatefrompng($path),
            IMAGETYPE_JPEG => imagecreatefromjpeg($path),
            default => throw new RuntimeException('Unsupported image type.'),
        };

        // Scale before rotating: rotating the full-size image would double peak memory.
        if ($pixels > self::MAX_PIXELS) {
            $image = imagescale($image, (int) ($width * sqrt(self::MAX_PIXELS / $pixels)));
        }

        $orientation = $type === IMAGETYPE_JPEG ? (@exif_read_data($path)['Orientation'] ?? 1) : 1;
        $rotation = [3 => 180, 6 => -90, 8 => 90][$orientation] ?? 0;
        if ($rotation !== 0) {
            $image = imagerotate($image, $rotation, 0);
        }

        imagepng($image, $target);

        return $target;
    }

    protected function ocr(string $png): string
    {
        $this->ocrPages++;
        // Request shape from the model card: thinking off, empty prompt (the model's
        // built-in system prompt does the work), one page per request.
        $request = fn () => $this->http->post($this->ollamaUrl.'/api/chat', [
            'timeout' => $this->timeout,
            'json' => [
                'model' => $this->model,
                'stream' => false,
                'think' => false,
                'messages' => [['role' => 'user', 'content' => '', 'images' => [base64_encode(file_get_contents($png))]]],
                'options' => ['num_ctx' => 32768, 'num_predict' => 24576],
            ],
        ]);

        try {
            $response = $request();
        } catch (ClientException $e) {
            if ($e->getResponse()->getStatusCode() !== 404) {
                throw $e;
            }
            // Model not pulled yet (fresh Ollama volume): fetch it once, then retry.
            $this->http->post($this->ollamaUrl.'/api/pull', ['timeout' => 3600, 'json' => ['model' => $this->model, 'stream' => false]]);
            $response = $request();
        }

        $content = json_decode((string) $response->getBody(), true)['message']['content'] ?? null;
        if (!is_string($content)) {
            throw new RuntimeException('Unexpected Ollama response.');
        }

        // The model sometimes wraps its Markdown in a code fence.
        return preg_replace('/\A\s*```[a-z]*\n|\n?```\s*\z/', '', $content);
    }

    protected function run(array $command): string
    {
        $process = new Process($command, timeout: 120);
        $process->mustRun();

        return $process->getOutput();
    }
}
