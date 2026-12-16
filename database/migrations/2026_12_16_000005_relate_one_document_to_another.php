<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * This document answers that one.
 *
 * A memo replies to a memo, a transmittal covers five attachments, a revised
 * circular supersedes the one from March. The office has always had these
 * relationships and the register has never been able to hold one, so they
 * live in people's heads and in title conventions — "RE:", "(revised)", a
 * code typed into a title — none of which anything can follow.
 *
 * ## It is directed, and the direction is the fact
 *
 * `document_relations` is from → to with a `kind`, and the pair is **not**
 * symmetric: "this supersedes that" read backwards is "that is superseded by
 * this", which is a different sentence about a different document. Storing
 * one row and rendering both readings is what keeps the two from disagreeing
 * — the alternative, a row each way, is two statements of one fact and the
 * first edit breaks the pair.
 *
 * ## Both ends cascade
 *
 * Unlike almost every other foreign key here, which is `nullOnDelete`
 * because the row is a record of something that happened. A relation is not:
 * it is a *statement about two live documents*, and half of one — "this
 * supersedes 〈nothing〉" — says less than nothing, it says something false.
 * The document being gone is itself the answer. The trail keeps the record
 * that the relation was made, which is where a record of an event belongs.
 *
 * ## The unique key is the triple, not the pair
 *
 * Two documents may be related twice in two different ways, and that is
 * ordinary: a covering letter both transmits and refers to the same annex.
 * What must not happen twice is the same sentence.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_relations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('from_document_id')->constrained('documents')->cascadeOnDelete();
            $table->foreignId('to_document_id')->constrained('documents')->cascadeOnDelete();
            $table->string('kind', 32);
            // Who said so, and when — kept beside the relation rather than
            // left to the trail, because the panel shows it and a join to an
            // audit table to render a list is the thing the snapshots
            // convention exists to avoid.
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('created_by_name')->nullable();
            $table->timestamps();

            $table->unique(['from_document_id', 'to_document_id', 'kind']);
            $table->index('to_document_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_relations');
    }
};
