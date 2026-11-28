<?php

namespace LukasTrkan\FlarumUploadOcr\Manticore;

use Carbon\Carbon;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Console\Command;
use RuntimeException;

class RebuildCommand extends Command
{
    protected $signature = 'upload-ocr:search-rebuild
        {--if-missing : Only rebuild when the tables do not exist (Manticore restarted without storage); quiet otherwise}';

    protected $description = 'Drop and rebuild the Manticore search tables from all posts and extracted attachments.';

    /** Shown in the admin stats. */
    public const LAST_REBUILD_SETTING = 'lukastrkan-upload-ocr.last_rebuild';

    public function handle(Client $manticore, PostIndexer $posts, SettingsRepositoryInterface $settings): int
    {
        $ifMissing = (bool) $this->option('if-missing');

        if (!$manticore->configured()) {
            $ifMissing || $this->error('MANTICORE_HOST is not set.');

            return $ifMissing ? self::SUCCESS : self::FAILURE;
        }

        try {
            if ($ifMissing && $manticore->tablesExist()) {
                return self::SUCCESS;
            }

            $started = microtime(true);
            $posts->build();
            $settings->set(self::LAST_REBUILD_SETTING, Carbon::now()->toIso8601String());
            $this->info(sprintf('Rebuilt in %.1fs.', microtime(true) - $started));
        } catch (RuntimeException $e) {
            // Scheduled every minute: Manticore being down is not news, search already falls back.
            if ($ifMissing) {
                return self::SUCCESS;
            }

            throw $e;
        }

        return self::SUCCESS;
    }
}
