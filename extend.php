<?php

use Flarum\Discussion\Discussion;
use Flarum\Discussion\Search\DiscussionSearcher;
use Flarum\Extend;
use Flarum\Post\Event\Posted;
use Flarum\Post\Event\Revised;
use Flarum\Post\Post;
use Flarum\Search\Database\DatabaseSearchDriver;
use FoF\Upload\File;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\ScheduleFinishCommand;
use LukasTrkan\FlarumUploadOcr\Admin;
use LukasTrkan\FlarumUploadOcr\IndexCommand;
use LukasTrkan\FlarumUploadOcr\Manticore;
use LukasTrkan\FlarumUploadOcr\Search\FulltextFilter;

return [
    // Admin page: OCR and search stats (the extension's page in the admin).
    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js')
        ->css(__DIR__.'/less/admin.less'),

    new Extend\Locales(__DIR__.'/locale'),

    (new Extend\Routes('api'))
        ->get('/upload-ocr/stats', 'upload-ocr.stats', Admin\StatsController::class)
        ->post('/upload-ocr/retry', 'upload-ocr.retry', Admin\RetryController::class),

    (new Extend\Console())
        ->command(IndexCommand::class)
        ->command(Manticore\RebuildCommand::class)
        // runInBackground() below makes the scheduler call `schedule:finish` when the
        // job exits; Flarum registers Laravel's schedule:run/list but not this one.
        ->command(ScheduleFinishCommand::class)
        // Polling instead of a WasSaved listener: no queue (Redis) needed, OCR never
        // runs inside an upload request, and files attached later are picked up too.
        // Overlap is prevented by a lock inside the command (it also covers manual runs).
        // In the background: an OCR batch can take minutes and schedule:run runs its
        // events one by one, so it would hold up every other scheduled task.
        ->schedule(IndexCommand::class, fn (Event $event) => $event->everyMinute()->runInBackground())
        // The index is derived data, so Manticore can run without persistent storage:
        // a restart leaves no tables and the next minute rebuilds them (search uses the
        // database meanwhile). The nightly rebuild repairs updates lost during an outage.
        ->schedule(Manticore\RebuildCommand::class, fn (Event $event) => $event->everyMinute(), ['--if-missing'])
        ->schedule(Manticore\RebuildCommand::class, fn (Event $event) => $event->dailyAt('04:00')),

    (new Extend\SearchDriver(DatabaseSearchDriver::class))
        ->setFulltext(DiscussionSearcher::class, FulltextFilter::class),

    // Manticore sync; every indexer is a no-op while MANTICORE_HOST is unset.
    (new Extend\SearchIndex())
        ->indexer(Post::class, Manticore\PostIndexer::class)
        ->indexer(Discussion::class, Manticore\DiscussionIndexer::class),

    (new Extend\Event())
        ->listen(Posted::class, Manticore\ReindexPost::class)
        ->listen(Revised::class, Manticore\ReindexPost::class)
        ->listen('eloquent.deleting: '.File::class, Manticore\ReindexFilePosts::class.'@deleting')
        ->listen('eloquent.deleted: '.File::class, Manticore\ReindexFilePosts::class.'@deleted'),
];
