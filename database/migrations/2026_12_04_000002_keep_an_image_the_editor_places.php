<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An image a document holds while it is being edited.
 *
 * The editor dropped images, and the reasoning was sound about the thing it
 * refused: an image in a `contenteditable` arrives as a `data:` URI, and
 * admitting one would put arbitrarily many megabytes of base64 into a column
 * written every two seconds, and then into a `.docx` built from it, with no
 * upload policy anywhere in the path. What was wrong was the conclusion. A
 * Word document with no pictures in it is not an office document, and an
 * editor that silently discards the one in the memorandum somebody opened is
 * worse than one that refuses to open it.
 *
 * So an image is **stored the way every other byte in this application is
 * stored**: it passes `UploadPolicy`, its bytes are written through
 * `FileStorage` at a path `FilePathFactory` derives, and the markup carries a
 * URL this application serves. The column holds a link, never a payload — the
 * property the old refusal was protecting is kept, and the capability is not
 * lost with it.
 *
 * ## Why a table of its own, and not `files`
 *
 * A `files` row is somebody's storage: it is listed in My Files, counted, moved,
 * shared, versioned, trashed and restored. An image inside a document is none
 * of those — it is a *part* of a document, like a version or a thumbnail or a
 * QR label, and giving it a row in `files` would put a dozen fragments of a
 * memorandum into the owner's file list the first time they pasted a chart.
 *
 * ## Content-addressed, per file
 *
 * `unique(file_id, sha256)` is what makes reading a document idempotent. Every
 * time a `.docx` is opened the editor lifts its pictures out of the archive,
 * and without this each open would store another copy of the same bytes under
 * another URL — a document opened forty times costing forty copies of its
 * letterhead. Keyed by *content*, the second open finds the first one's row.
 *
 * Per file rather than globally, because this is not a deduplicating store: a
 * row reachable from two documents would be deleted by whichever of them was
 * purged first, and the one still pointing at it would lose its picture with
 * no record of why. One file's images belong to that file and die with it.
 *
 * Both keys cascade, for the reason `file_edit_drafts` does: this is not a
 * record of something that happened — `activity_logs` is — and an image
 * belonging to a purged file is a picture in a document nobody can open.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_editor_images', function (Blueprint $table) {
            $table->id();

            $table->foreignId('file_id')->constrained()->cascadeOnDelete();

            /*
             * The handle the markup carries, and therefore the one thing about
             * this row a browser ever sees. Opaque and generated here, exactly
             * as `files.public_id` is: an id in a URL that can be counted up
             * to is a way to walk a store.
             */
            $table->string('public_id', 26)->unique();

            /*
             * What is in the bytes, so opening the same document twice does
             * not store its pictures twice. Hex sha-256 at 64 characters.
             */
            $table->string('sha256', 64);

            $table->string('disk', 32)->default('documents');
            $table->string('storage_path');
            $table->string('mime_type', 128);
            $table->string('extension', 16);
            $table->unsignedBigInteger('size_bytes')->default(0);

            /*
             * Who placed it. `nullOnDelete` beside a snapshot nowhere, because
             * nothing renders this — it is here so an administrator sweeping
             * storage can answer "who put this here", which is a question
             * about a live account or about nobody.
             */
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->unique(['file_id', 'sha256']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_editor_images');
    }
};
