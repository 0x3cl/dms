<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who tried to sign in, from where, and whether it worked.
 *
 * Nothing recorded sign-in at all, on an installation whose administrator can
 * read every document the institute has filed. The three audit tables answer
 * what happened *to a document or a file*; none of them answers the question
 * somebody asks first when an account behaves oddly — when did this account
 * last sign in, and were there attempts that failed.
 *
 * A table of its own rather than a fourth kind of row in `activity_logs`, and
 * the reason is the one that keeps those three apart: the audience.
 * `activity_logs` is a report about *storage*, behind `activity-trails.read`,
 * and a sign-in is not something that happened to a file. More to the point,
 * this table has rows with **no account at all** — a failed attempt on an
 * identifier that does not exist is exactly the row worth keeping — and
 * `activity_logs` is built around an actor snapshot.
 *
 * Three decisions about the columns.
 *
 * **The identifier is stored as typed.** It is what somebody put in the box,
 * which on a failure is the only thing there is; resolving it to an account
 * would discard the interesting case and would be a lookup against a column
 * this row exists to be suspicious about.
 *
 * **There is no password and nothing derived from one.** Not a length, not a
 * hash, not a prefix. An audit row that narrows a credential is a way to
 * attack it by reading the report written to protect it.
 *
 * **`user_id` is `nullOnDelete`**, as every other record of something that
 * happened here is: the row outlives the account, which is the case somebody
 * is most likely to be reading it in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sign_in_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // As typed. See above.
            $table->string('identifier');
            $table->boolean('succeeded');
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();

            // The two questions this table is read with: "show me this
            // account's recent sign-ins" and "show me what has been failing".
            $table->index(['user_id', 'occurred_at']);
            $table->index(['succeeded', 'occurred_at']);
            $table->index('identifier');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sign_in_attempts');
    }
};
