<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema) {
        $schema->create('upload_ocr_texts', function (Blueprint $table) use ($schema) {
            $table->unsignedInteger('file_id')->primary();
            // Pages separated by "\f" (form feed), the same convention as pdftotext.
            $table->longText('content')->nullable();
            $table->string('status', 16); // done | failed
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('extracted_at')->nullable();

            $table->foreign('file_id')->references('id')->on('fof_upload_files')->cascadeOnDelete();

            if (in_array($schema->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->fullText('content');
            }
        });
    },
    'down' => function (Builder $schema) {
        $schema->dropIfExists('upload_ocr_texts');
    },
];
