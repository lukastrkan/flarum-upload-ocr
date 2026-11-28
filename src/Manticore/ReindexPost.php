<?php

namespace LukasTrkan\FlarumUploadOcr\Manticore;

use Flarum\Post\Event\Posted;
use Flarum\Post\Event\Revised;

/**
 * fof/upload links files to a post on Posted/Revised, after the model events that
 * trigger the regular indexer. Re-index once more so the post's attachments (already
 * OCR'd files reused in a new post) are in Manticore right away. Registered after
 * fof/upload's listener, since fof/upload is a dependency and boots first.
 */
class ReindexPost
{
    public function __construct(protected PostIndexer $posts)
    {
    }

    public function handle(Posted|Revised $event): void
    {
        $this->posts->save([$event->post]);
    }
}
