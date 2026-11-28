<?php

namespace LukasTrkan\FlarumUploadOcr;

use Carbon\Carbon;
use Flarum\Post\CommentPost;
use FoF\Upload\File;
use LukasTrkan\FlarumUploadOcr\Manticore\PostIndexer;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Throwable;

class IndexCommand extends Command
{
    protected $signature = 'upload-ocr:index
        {--file=* : Only these file IDs (re-extracts even if already done)}
        {--limit=0 : Stop after this many files (0 = no limit)}';

    protected $description = 'Extract text from fof/upload attachments so discussion search can find it.';

    /** A file that failed this many times is left alone until re-run with --file (or "retry" in the admin). */
    public const MAX_ATTEMPTS = 3;

    /** @return array{url: string, model: string, maxPages: int, timeout: int} */
    public static function config(): array
    {
        return [
            'url' => (string) getenv('OCR_OLLAMA_URL'),
            'model' => getenv('OCR_MODEL') ?: 'llamaindex/ocria-1',
            'maxPages' => (int) (getenv('OCR_MAX_PAGES') ?: 20),
            'timeout' => (int) (getenv('OCR_TIMEOUT') ?: 900),
        ];
    }

    /** Files OCR applies to: a supported type, attached to a post (media-library-only files are never searchable). */
    public static function eligible(): EloquentBuilder
    {
        return File::query()
            ->whereIn('type', Extractor::MIME_TYPES)
            ->whereExists(fn (Builder $q) => $q->from('fof_upload_file_posts')->whereColumn('fof_upload_file_posts.file_id', 'fof_upload_files.id'));
    }

    /** Eligible files not done and not given up. */
    public static function pending(): EloquentBuilder
    {
        return self::eligible()->whereNotExists(fn (Builder $q) => $q->from('upload_ocr_texts')
            ->whereColumn('upload_ocr_texts.file_id', 'fof_upload_files.id')
            ->where(fn (Builder $q) => $q->where('status', 'done')->orWhere('attempts', '>=', self::MAX_ATTEMPTS)));
    }

    /** Seconds after which a run stops starting new files (a CPU-only backfill can take days). */
    protected const RUN_BUDGET = 3600;

    public function handle(ConnectionInterface $db, FileReader $reader, Repository $cache, PostIndexer $posts): int
    {
        $ollamaUrl = self::config()['url'];
        if ($ollamaUrl === '') {
            // Runs every minute from the scheduler; stay quiet when OCR isn't configured.
            $this->output->isVerbose() && $this->info('OCR_OLLAMA_URL is not set, nothing to do.');

            return self::SUCCESS;
        }

        // One run at a time, scheduled or manual, so no file is OCR'd twice. The TTL
        // only matters if a run dies without releasing; a live run stops picking up
        // files after RUN_BUDGET, so it finishes well inside it.
        // ponytail: one file still OCR'ing past the TTL (20 pages x a slow CPU) could overlap the next run.
        $lock = $cache->getStore()->lock('upload-ocr:index', 6 * 3600);
        if (!$lock->get()) {
            $this->output->isVerbose() && $this->info('Another run is in progress.');

            return self::SUCCESS;
        }

        try {
            $this->index($db, $reader, $posts, $ollamaUrl);
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }

    protected function index(ConnectionInterface $db, FileReader $reader, PostIndexer $posts, string $ollamaUrl): void
    {
        $config = self::config();
        $extractor = new Extractor($reader, $ollamaUrl, $config['model'], $config['maxPages'], $config['timeout']);
        $runStarted = microtime(true);

        $ids = array_map('intval', $this->option('file'));

        $query = $ids
            ? File::query()->whereIn('type', Extractor::MIME_TYPES)->whereIn('id', $ids)
            : self::pending();
        $query->orderBy('id');

        if ($limit = (int) $this->option('limit')) {
            $query->limit($limit);
        }

        foreach ($query->cursor() as $file) {
            /** @var File $file */
            if (!$ids && microtime(true) - $runStarted > self::RUN_BUDGET) {
                $this->info('Time budget used up, the next scheduled run continues.');
                break;
            }
            $started = microtime(true);
            $row = $db->table('upload_ocr_texts')->where('file_id', $file->id);
            $attempts = ($row->value('attempts') ?? 0) + 1;

            try {
                $text = $extractor->extract($file);
                $seconds = microtime(true) - $started;
                $row->updateOrInsert(['file_id' => $file->id], [
                    'content' => $text,
                    'status' => 'done',
                    'attempts' => $attempts,
                    'error' => null,
                    'extracted_at' => Carbon::now(),
                    'ocr_pages' => $extractor->ocrPages,
                    'duration_ms' => (int) round($seconds * 1000),
                ]);
                // Make the new text searchable in Manticore (no-op without MANTICORE_HOST).
                $posts->save(CommentPost::query()->with('discussion')->whereIn('id', $file->posts()->pluck('posts.id'))->get()->all());
                $this->info(sprintf('#%d %s: %d chars, %d OCR pages in %.1fs', $file->id, $file->base_name, mb_strlen($text), $extractor->ocrPages, $seconds));
            } catch (Throwable $e) {
                $row->updateOrInsert(['file_id' => $file->id], [
                    'status' => 'failed',
                    'attempts' => $attempts,
                    'error' => mb_substr($e->getMessage(), 0, 2000),
                    'extracted_at' => Carbon::now(),
                ]);
                $this->error(sprintf('#%d %s: %s', $file->id, $file->base_name, $e->getMessage()));
            }
        }
    }
}
