<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which delete withdrew this document.
 *
 * A document and its file were two rows that could be thrown away separately,
 * and both halves of that were wrong on screen. Deleting the file from My
 * Files left the document on the register — its page opened, its tracking code
 * resolved, and its file route answered 404, so a document that looked intact
 * could not be opened by anybody. Withdrawing the document from the register
 * left the file sitting in My Files, where the one person who had just decided
 * to withdraw it would not think to look for it.
 *
 * They are one act now: deleting either trashes both, restoring either brings
 * both back. Which needs the same identifier the file trash already uses, for
 * the same reason — a document withdrawn on its own last week, whose file is
 * deleted today, must stay withdrawn when that file is restored. Nobody asked
 * for that one back, and `deleted_at` cannot tell the two cases apart:
 * second-precision, and inferring intent by comparing timestamps is the guess
 * an audit trail must not make.
 *
 * Nullable with no backfill. A document withdrawn before this column existed
 * carries null, and null matches nothing — so it restores exactly as it did,
 * on its own, rather than dragging an unrelated file back with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table): void {
            $table->uuid('deleted_batch')->nullable()->after('deleted_at');
            // Restore reads this to find the delete's other members.
            $table->index('deleted_batch', 'documents_deleted_batch_index');
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table): void {
            $table->dropIndex('documents_deleted_batch_index');
            $table->dropColumn('deleted_batch');
        });
    }
};
