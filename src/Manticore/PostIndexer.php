<?php

namespace LukasTrkan\FlarumUploadOcr\Manticore;

use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;
use Flarum\Search\IndexerInterface;
use Throwable;

/**
 * Keeps Manticore in step with posts. Visibility is never indexed: search reads the
 * matching IDs back through the database with whereVisibleTo, so hidden posts, private
 * discussions and permissions are always decided by Flarum itself.
 */
class PostIndexer implements IndexerInterface
{
    /** Per document; a 100-page OCR'd PDF must not become one giant row. */
    protected const MAX_CHARS = 1_000_000;

    public function __construct(
        protected Client $manticore,
        protected ConnectionInterface $db,
        protected LoggerInterface $log,
    ) {
    }

    public static function index(): string
    {
        return 'upload-ocr-manticore-posts';
    }

    /** @param Post[] $models */
    public function save(array $models): void
    {
        if (!$this->manticore->configured()) {
            return;
        }

        $posts = array_filter($models, fn (Post $post) => $post instanceof CommentPost && $post->exists);

        // Hidden posts stay indexed: the database filter drops them for actors who
        // can't see them, and moderators can still find them.
        try {
            $this->write($posts);
        } catch (Throwable $e) {
            // Never fail the request that saved the post; `upload-ocr:search-rebuild` repairs drift.
            $this->log->warning('[upload-ocr] Manticore index update failed: '.$e->getMessage());
        }
    }

    /** @param Post[] $models */
    public function delete(array $models): void
    {
        // Core calls delete() on hide too; only remove rows for posts that are really gone.
        $gone = array_map(fn (Post $post) => $post->id, array_filter($models, fn (Post $post) => !$post->exists));
        if (!$gone || !$this->manticore->configured()) {
            return;
        }

        try {
            $this->manticore->delete($gone);
        } catch (Throwable $e) {
            $this->log->warning('[upload-ocr] Manticore delete failed: '.$e->getMessage());
        }
    }

    public function build(): void
    {
        $this->manticore->recreateTables();

        CommentPost::query()->with('discussion')->chunkById(200, fn ($posts) => $this->write($posts->all()));
    }

    public function flush(): void
    {
        $this->manticore->truncate();
    }

    /** @param CommentPost[] $posts */
    protected function write(array $posts): void
    {
        if (!$posts) {
            return;
        }

        $ids = array_map(fn (Post $post) => $post->id, $posts);
        $attachments = $this->attachmentText($ids);

        $rows = [];
        $attachmentRows = [];
        foreach ($posts as $post) {
            $rows[$post->id] = [
                // The title rides on the first post so a title match finds the discussion.
                'title' => $post->number === 1 ? (string) $post->discussion?->title : '',
                'content' => mb_substr(self::text((string) $post->content), 0, self::MAX_CHARS),
                'discussion_id' => (int) $post->discussion_id,
            ];
            if (isset($attachments[$post->id])) {
                $attachmentRows[$post->id] = [
                    'content' => mb_substr($attachments[$post->id], 0, self::MAX_CHARS),
                    'discussion_id' => (int) $post->discussion_id,
                ];
            }
        }

        $this->manticore->replace('posts', $rows);
        // Drop stale attachment rows (file removed from the post), then write current ones.
        $this->manticore->delete(array_diff($ids, array_keys($attachmentRows)), 'id', ['attachments']);
        $this->manticore->replace('attachments', $attachmentRows);
    }

    /**
     * Post source without markup. BBCode tags go entirely, attributes included: fof/upload's
     * [upl-image-preview uuid=… url=…] would otherwise make uuids and storage paths
     * searchable. Text between tags (e.g. a file name) stays.
     */
    public static function text(string $source): string
    {
        return preg_replace('/\[\/?[a-z][\w-]*(?:[ =][^\]]*)?\]/i', ' ', strip_tags($source));
    }

    /**
     * @param int[] $postIds
     * @return array<int, string> post ID => text of all its extracted attachments
     */
    protected function attachmentText(array $postIds): array
    {
        return $this->db->table('fof_upload_file_posts')
            ->join('upload_ocr_texts', 'upload_ocr_texts.file_id', '=', 'fof_upload_file_posts.file_id')
            ->whereIn('fof_upload_file_posts.post_id', $postIds)
            ->where('upload_ocr_texts.status', 'done')
            ->get(['fof_upload_file_posts.post_id', 'upload_ocr_texts.content'])
            ->groupBy('post_id')
            ->map(fn ($rows) => $rows->pluck('content')->implode("\f"))
            ->all();
    }
}
