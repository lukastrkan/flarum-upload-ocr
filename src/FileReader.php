<?php

namespace LukasTrkan\FlarumUploadOcr;

use FoF\Upload\File;
use FoF\Upload\Formatter\TextPreview\TextSnippets;

/**
 * Reuses fof/upload's storage-agnostic reader (local, S3, private-shared, URL fallback)
 * instead of duplicating its adapter logic.
 */
class FileReader extends TextSnippets
{
    /** @return resource|null */
    public function stream(File $file)
    {
        return $this->open($file);
    }
}
