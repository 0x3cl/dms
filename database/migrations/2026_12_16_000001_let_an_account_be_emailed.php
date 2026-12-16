<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether this account wants its notifications by email as well as in the bell.
 *
 * It defaults to **true**, which is the only default that makes the feature do
 * anything: a preference nobody has found yet is off for everybody, and the
 * failure this exists to fix — a document tagged to somebody who is not in the
 * app that day reaching nobody, with no screen saying so — would go on
 * happening until each person opted in one at a time.
 *
 * Switching it on costs nothing on an installation that has not configured a
 * mailer, because the channel is only added when one is. See
 * {@see \App\Support\Notifier}.
 *
 * Not nullable: a three-state answer here would mean "yes", "no" and "has not
 * said", and nothing in the application would ever ask the third differently
 * from the first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('email_notifications')->default(true)->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('email_notifications');
        });
    }
};
