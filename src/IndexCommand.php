<?php

namespace LukasTrkan\FlarumUploadOcr;

use Carbon\Carbon;
use Flarum\Post\CommentPost;
use FoF\Upload\File;
use LukasTrkan\FlarumUploadOcr\Manticore\PostIndexer;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Throwable;

class IndexCommand extends Command
{
    protected $signature = 'upload-ocr:index
        {--file=* : Only these file IDs (re-extracts even if already done)}
        {--limit=0 : Stop after this many files (0 = no limit)}';

    protected $description = 'Extract text from fof/upload attachments so discussion search can find it.';

    /** A file that failed this many times is left alone until re-run with --file. */
    protected const MAX_ATTEMPTS = 3;

    /** Seconds after which a run stops starting new files (a CPU-only backfill can take days). */
    protected const RUN_BUDGET = 3600;

    public function handle(ConnectionInterface $db, FileReader $reader, Repository $cache, PostIndexer $posts): int
    {
        $ollamaUrl = (string) getenv('OCR_OLLAMA_URL');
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
        $extractor = new Extractor(
            $reader,
            $ollamaUrl,
            getenv('OCR_MODEL') ?: 'llamaindex/ocria-1',
            (int) (getenv('OCR_MAX_PAGES') ?: 20),
            (int) (getenv('OCR_TIMEOUT') ?: 900),
        );
        $runStarted = microtime(true);

        $ids = array_map('intval', $this->option('file'));

        $query = File::query()
            ->whereIn('type', Extractor::MIME_TYPES)
            ->orderBy('id');

        if ($ids) {
            $query->whereIn('id', $ids);
        } else {
            $query
                // Only files in posts are searchable; media-library-only files would waste OCR time.
                ->whereExists(fn (Builder $q) => $q->from('fof_upload_file_posts')->whereColumn('fof_upload_file_posts.file_id', 'fof_upload_files.id'))
                ->whereNotExists(fn (Builder $q) => $q->from('upload_ocr_texts')
                    ->whereColumn('upload_ocr_texts.file_id', 'fof_upload_files.id')
                    ->where(fn (Builder $q) => $q->where('status', 'done')->orWhere('attempts', '>=', self::MAX_ATTEMPTS)));
        }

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
                $row->updateOrInsert(['file_id' => $file->id], [
                    'content' => $text,
                    'status' => 'done',
                    'attempts' => $attempts,
                    'error' => null,
                    'extracted_at' => Carbon::now(),
                ]);
                // Make the new text searchable in Manticore (no-op without MANTICORE_HOST).
                $posts->save(CommentPost::query()->with('discussion')->whereIn('id', $file->posts()->pluck('posts.id'))->get()->all());
                $this->info(sprintf('#%d %s: %d chars in %.1fs', $file->id, $file->base_name, mb_strlen($text), microtime(true) - $started));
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
