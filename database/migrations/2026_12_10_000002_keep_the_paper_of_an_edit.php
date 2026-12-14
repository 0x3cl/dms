<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which sheet an edit is being written onto.
 *
 * The orientation's own column records which way up the paper is, and says
 * nothing about how big it is — so an edit moved to A4 or Legal reopened as
 * Letter and committed as Letter, which is a page size somebody chose being
 * discarded by the autosave that was meant to keep their work.
 *
 * Nullable with no backfill, for the reason the orientation is: null is the
 * honest answer for a draft written before the control existed, and the paper
 * is then read out of the stored document, which is where it has always been.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('file_edit_drafts', function (Blueprint $table) {
            $table->string('paper', 16)->nullable()->after('orientation');
        });
    }

    public function down(): void
    {
        Schema::table('file_edit_drafts', function (Blueprint $table) {
            $table->dropColumn('paper');
        });
    }
};
