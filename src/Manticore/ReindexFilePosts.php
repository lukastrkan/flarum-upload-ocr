<?php

namespace LukasTrkan\FlarumUploadOcr\Manticore;

use Flarum\Post\CommentPost;
use FoF\Upload\File;

/**
 * Deleting a file cascades away its post links and extracted text in the database,
 * but not in Manticore; without this the post would keep matching the deleted
 * file's text. The links are read before the delete and re-indexed after it.
 */
class ReindexFilePosts
{
    /** @var array<int, int[]> file ID => post IDs, between deleting and deleted */
    protected static array $pending = [];

    public function __construct(protected PostIndexer $posts)
    {
    }

    public function deleting(File $file): void
    {
        self::$pending[$file->id] = $file->posts()->pluck('posts.id')->all();
    }

    public function deleted(File $file): void
    {
        $postIds = self::$pending[$file->id] ?? [];
        unset(self::$pending[$file->id]);

        if ($postIds) {
            $this->posts->save(CommentPost::query()->with('discussion')->whereIn('id', $postIds)->get()->all());
        }
    }
}
