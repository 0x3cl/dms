<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When this person was last nudged about this document.
 *
 * The stamp is what turns a reminder into a *reminder* rather than a weekly
 * repetition of the same sentence: a document somebody has decided not to
 * acknowledge yet must not arrive in their inbox every Monday until they
 * give in, because the inevitable end of that is a mail rule that files every
 * message from this application away unread — which costs the office the one
 * channel that reaches somebody who is not in the app.
 *
 * On the **pivot** rather than on the document, because the question is per
 * person: five people are tagged on a circular, three acknowledge it on
 * Tuesday, and the two who did not are the two to ask again.
 *
 * Nullable with no backfill, and null means "never reminded", which is true
 * of every row written before this existed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_recipients', function (Blueprint $table) {
            $table->timestamp('reminded_at')->nullable()->after('revoked_by');
            // The sweep asks "tagged, not revoked, not reminded lately", and
            // this is the column that makes the last clause an index lookup
            // rather than a scan of every tagging the office has ever made.
            $table->index('reminded_at');
        });
    }

    public function down(): void
    {
        Schema::table('document_recipients', function (Blueprint $table) {
            $table->dropIndex(['reminded_at']);
            $table->dropColumn('reminded_at');
        });
    }
};
