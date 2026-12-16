<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The words inside a file, so a search can find a document by what it says.
 *
 * A table of its own and not a column on `files`, for three reasons. The body
 * is a `longText` and every listing selects from `files`, so a column would be
 * read on every page of every folder to be used by none of them. It is keyed on
 * `(file_id, version)`, because a replacement means the current text and the
 * text a reader downloaded on Monday are two different things. And it carries
 * `source` — which extractor produced it — because text read out of a `.docx`
 * and text guessed at by OCR are not the same claim, and a screen that quoted
 * them identically would be overstating one of them.
 *
 * `cascadeOnDelete`: this is derived from the bytes, like a thumbnail, not a
 * record of something that happened. Purging the file must take it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_texts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('file_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version')->default(1);
            // plain, word, sheet, pdf, ocr — stated rather than inferred.
            $table->string('source', 16);
            $table->unsignedInteger('characters')->default(0);
            $table->longText('body')->nullable();
            // Null means "this was looked at and had nothing readable in it",
            // which is a different answer from "nobody has looked yet" — the
            // absence of the row.
            $table->timestamp('extracted_at')->nullable();
            $table->timestamps();

            $table->unique(['file_id', 'version']);
        });

        /*
         * A FULLTEXT index, added in raw SQL because the builder's `fullText()`
         * is fine and this says plainly which column and which engine. The
         * search falls back to `like` where MATCH is unavailable, so an install
         * on a storage engine without it still works, more slowly.
         */
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            Schema::table('file_texts', function (Blueprint $table) {
                $table->fullText('body');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('file_texts');
    }
};
