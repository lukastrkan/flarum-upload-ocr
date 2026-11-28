<?php

namespace LukasTrkan\FlarumUploadOcr\Admin;

use Carbon\Carbon;
use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\Client as Http;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionInterface;
use LukasTrkan\FlarumUploadOcr\IndexCommand;
use LukasTrkan\FlarumUploadOcr\Manticore\Client as Manticore;
use LukasTrkan\FlarumUploadOcr\Manticore\RebuildCommand;
use Throwable;

/**
 * Everything the admin page shows, computed on request. Live checks (Ollama,
 * Manticore) use short timeouts so a dead service can't hang the page.
 */
class Stats
{
    protected const RECENT_FAILURES = 10;

    public function __construct(
        protected ConnectionInterface $db,
        protected Manticore $manticore,
        protected SettingsRepositoryInterface $settings,
        protected Repository $cache,
    ) {
    }

    public function all(): array
    {
        return [
            'ocr' => $this->ocr(),
            'search' => $this->search(),
            'scheduler' => ['lastRunAt' => $this->iso($this->cache->get('flarum:schedule:last_run'))],
        ];
    }

    protected function ocr(): array
    {
        $config = IndexCommand::config();
        $texts = $this->db->table('upload_ocr_texts');

        $done = (clone $texts)->where('status', 'done');
        $failed = (clone $texts)->where('status', 'failed');

        // Seconds per OCR'd page, from files whose timing was recorded. Duration
        // includes pdftotext/rendering, which is noise next to model inference.
        $timed = (clone $done)->where('ocr_pages', '>', 0)->whereNotNull('duration_ms');
        $pages = (int) (clone $timed)->sum('ocr_pages');
        $avg = $pages ? (clone $timed)->sum('duration_ms') / $pages / 1000 : null;
        $max = $pages ? (clone $timed)->max($this->db->raw('duration_ms / ocr_pages')) / 1000 : null;

        return [
            'configured' => $config['url'] !== '',
            'model' => $config['model'],
            'timeout' => $config['timeout'],
            'maxPages' => $config['maxPages'],
            'ollama' => $config['url'] !== '' ? $this->ollama($config['url'], $config['model']) : null,
            'files' => [
                'eligible' => IndexCommand::eligible()->count(),
                'done' => (clone $done)->count(),
                'retrying' => (clone $failed)->where('attempts', '<', IndexCommand::MAX_ATTEMPTS)->count(),
                'givenUp' => (clone $failed)->where('attempts', '>=', IndexCommand::MAX_ATTEMPTS)->count(),
                'pending' => IndexCommand::pending()->count(),
            ],
            'ocrPages' => $pages,
            'secondsPerPage' => $avg === null ? null : round($avg, 1),
            'slowestSecondsPerPage' => $max === null ? null : round((float) $max, 1),
            'lastExtractedAt' => $this->iso((clone $done)->max('extracted_at')),
            'failures' => (clone $failed)
                ->join('fof_upload_files', 'fof_upload_files.id', '=', 'upload_ocr_texts.file_id')
                ->orderByDesc('extracted_at')
                ->limit(self::RECENT_FAILURES)
                ->get(['file_id', 'fof_upload_files.base_name', 'attempts', 'error', 'extracted_at'])
                ->map(fn ($row) => [
                    'fileId' => (int) $row->file_id,
                    'name' => $row->base_name,
                    'attempts' => (int) $row->attempts,
                    'givenUp' => $row->attempts >= IndexCommand::MAX_ATTEMPTS,
                    'error' => $row->error,
                    'at' => $this->iso($row->extracted_at),
                ])->all(),
        ];
    }

    protected function ollama(string $url, string $model): array
    {
        try {
            $tags = json_decode((string) (new Http())->get(rtrim($url, '/').'/api/tags', ['timeout' => 3])->getBody(), true);
            $names = array_column($tags['models'] ?? [], 'name');

            // Not pulled yet is fine: the indexer pulls it on the first OCR request.
            return ['reachable' => true, 'modelPulled' => in_array($model, $names, true) || in_array("$model:latest", $names, true), 'error' => null];
        } catch (Throwable $e) {
            return ['reachable' => false, 'modelPulled' => null, 'error' => $e->getMessage()];
        }
    }

    protected function search(): array
    {
        $manticore = null;
        if ($this->manticore->configured()) {
            try {
                $manticore = [
                    'reachable' => true,
                    'posts' => $this->manticore->count('posts'),
                    'attachments' => $this->manticore->count('attachments'),
                    'error' => null,
                ];
            } catch (Throwable $e) {
                $manticore = ['reachable' => false, 'posts' => null, 'attachments' => null, 'error' => $e->getMessage()];
            }
        }

        return [
            'engine' => $manticore && $manticore['reachable'] ? 'manticore' : 'database',
            'manticore' => $manticore,
            'lastRebuildAt' => $this->settings->get(RebuildCommand::LAST_REBUILD_SETTING),
        ];
    }

    protected function iso(mixed $time): ?string
    {
        return $time ? Carbon::parse($time)->toIso8601String() : null;
    }
}
