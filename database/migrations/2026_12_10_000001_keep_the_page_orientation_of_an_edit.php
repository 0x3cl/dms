<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which way up the paper is, while an edit is in progress.
 *
 * Orientation is a property of the document's *section*, not of anything in
 * its body — there is no element in the editor's vocabulary that could mean
 * "the rest of this is landscape", and inventing one would be a mark in the
 * text standing for a page setting. So it cannot ride along in `body`, and
 * without a column of its own an edit that turned the page would read as
 * portrait again on the next open and commit as portrait.
 *
 * Nullable with no backfill, because null is the honest answer for a draft
 * written before the control existed: the orientation is then taken from the
 * stored document, which is where it has always been.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('file_edit_drafts', function (Blueprint $table) {
            $table->string('orientation', 10)->nullable()->after('format');
        });
    }

    public function down(): void
    {
        Schema::table('file_edit_drafts', function (Blueprint $table) {
            $table->dropColumn('orientation');
        });
    }
};
