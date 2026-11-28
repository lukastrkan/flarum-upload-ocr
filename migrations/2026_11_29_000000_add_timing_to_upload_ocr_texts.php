<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

// For the admin stats: how long OCR takes per page on this hardware (what
// OCR_TIMEOUT should be tuned to). Null on rows extracted before this existed.
return [
    'up' => function (Builder $schema) {
        $schema->table('upload_ocr_texts', function (Blueprint $table) {
            $table->unsignedSmallInteger('ocr_pages')->nullable(); // pages sent to the model (0 = text layer only)
            $table->unsignedInteger('duration_ms')->nullable();
        });
    },
    'down' => function (Builder $schema) {
        $schema->table('upload_ocr_texts', function (Blueprint $table) {
            $table->dropColumn(['ocr_pages', 'duration_ms']);
        });
    },
];
