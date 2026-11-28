<?php

namespace LukasTrkan\FlarumUploadOcr\Manticore;

use Flarum\Discussion\Discussion;
use Flarum\Post\CommentPost;
use Flarum\Search\IndexerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Discussions have no rows of their own (the title is stored on the first post), so
 * this only forwards: a rename re-indexes the first post, a deletion drops the
 * discussion's rows (the database cascade deletes its posts without firing events).
 */
class DiscussionIndexer implements IndexerInterface
{
    public function __construct(
        protected Client $manticore,
        protected PostIndexer $posts,
        protected LoggerInterface $log,
    ) {
    }

    public static function index(): string
    {
        return 'upload-ocr-manticore-discussions';
    }

    /** @param Discussion[] $models */
    public function save(array $models): void
    {
        // Every reply updates the discussion (counters, last_posted_at); only a rename matters here.
        $renamed = array_filter($models, fn (Discussion $d) => $d->wasChanged('title'));
        $firstPostIds = array_filter(array_map(fn (Discussion $d) => $d->first_post_id, $renamed));
        if ($firstPostIds && $this->manticore->configured()) {
            $this->posts->save(CommentPost::query()->with('discussion')->whereIn('id', $firstPostIds)->get()->all());
        }
    }

    /** @param Discussion[] $models */
    public function delete(array $models): void
    {
        $gone = array_map(fn (Discussion $d) => $d->id, array_filter($models, fn (Discussion $d) => !$d->exists));
        if (!$gone || !$this->manticore->configured()) {
            return;
        }

        try {
            $this->manticore->delete($gone, 'discussion_id');
        } catch (Throwable $e) {
            $this->log->warning('[upload-ocr] Manticore delete failed: '.$e->getMessage());
        }
    }

    public function build(): void
    {
        // Covered by PostIndexer::build().
    }

    public function flush(): void
    {
    }
}
