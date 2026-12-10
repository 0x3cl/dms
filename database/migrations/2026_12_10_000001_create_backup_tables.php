<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backups: the schedule, the attempts, and the off-site account.
 *
 * Three tables because there are three different kinds of thing here, and
 * collapsing any two of them loses something:
 *
 * - `backup_settings` is **one row** — when archives are taken, what goes into
 *   them, and how long they are kept. A singleton, like `upload_settings`.
 * - `backup_runs` is **one row per attempt to produce one archive**. A run is
 *   per *target*: asking for the database and the files produces two runs and
 *   two archives, each with its own progress, its own notification and its own
 *   download, because they fail independently and a half-finished pair is worse
 *   than one honest failure beside one success.
 * - `google_drive_settings` is the account archives are mirrored to, and it is
 *   its own row rather than columns here because it answers a different
 *   question: *where* copies go, and whether there is anywhere to put them.
 *
 * The archive itself is a **file**, on the `backups` disk, and is deliberately
 * not a row. The listing is read from the disk, so deleting an archive stops it
 * being listed while the run row goes on answering "a backup was taken at 02:00
 * and it was 61 MB".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_settings', function (Blueprint $table) {
            $table->id();

            /*
             * Off on a fresh install, deliberately. Automatic backups need a
             * supervised queue worker and a `schedule:run` cron, and an install
             * that has neither would queue a run every night that never
             * finishes — the module announcing itself as broken before anybody
             * had configured it.
             */
            $table->boolean('is_enabled')->default(false);

            $table->string('frequency', 16)->default('daily');

            // ['database', 'files'] — one run, and one archive, per entry.
            $table->json('targets')->nullable();

            // 0 = Sunday, matching Carbon's dayOfWeek. Weekly only.
            $table->json('weekdays')->nullable();
            // 1…31, clamped to the last day of a shorter month. Monthly only.
            $table->json('month_days')->nullable();
            // ['02:00', …]. Applies to every frequency, capped at MAX_TIMES.
            $table->json('times')->nullable();

            /*
             * Retention. 0 means keep everything — and whatever this says,
             * `backups:prune` never removes the newest archive of a target,
             * because a retention window must not be able to leave an install
             * with no backup at all.
             */
            $table->unsignedSmallInteger('keep_for_days')->default(30);

            /*
             * Scheduler bookkeeping: the last moment a due run was queued, so a
             * scheduler that was down through several of the day's times
             * produces one run rather than one per missed slot.
             */
            $table->timestamp('last_run_at')->nullable();

            $table->foreignId('updated_by_id')->nullable()->constrained('users')->nullOnDelete();
            // Snapshotted, so "who turned this off" stays answerable after that
            // person has left.
            $table->string('updated_by_name')->nullable();
            $table->timestamps();
        });

        Schema::create('backup_runs', function (Blueprint $table) {
            $table->id();

            // Null is meaningful: nobody asked for it, the schedule did.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // Snapshotted beside the key, as every actor in this application is.
            $table->string('requested_by_name')->nullable();

            $table->string('type', 8);
            $table->string('target', 16)->default('database');

            $table->string('status', 16)->default('queued')->index();
            $table->unsignedTinyInteger('progress')->default(0);

            /*
             * Unique, because an archive with no run behind it is adopted by a
             * stand-in row keyed on this path, and two rows claiming one archive
             * is two answers about whether it reached Drive. MySQL permits many
             * NULLs in a unique index, which is what a queued run needs.
             */
            $table->string('path')->nullable()->unique();
            $table->unsignedBigInteger('size')->nullable();

            // Kept in full here and deliberately not broadcast: a dump's stderr
            // can name the database host, port and user.
            $table->text('error')->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();

            /*
             * The off-site copy. `drive_status` doubles as the request flag and
             * is snapshotted when the run is created — 'queued' asked for a
             * copy, null never did — so disconnecting the account midway cannot
             * change what an already-queued run does.
             *
             * Only the mirror writes these columns, and it writes nothing else.
             */
            $table->string('drive_status', 16)->nullable()->index();
            $table->unsignedTinyInteger('drive_progress')->default(0);
            $table->string('drive_file_id')->nullable();
            $table->text('drive_error')->nullable();
            $table->timestamp('drive_completed_at')->nullable();

            $table->timestamps();
        });

        Schema::create('google_drive_settings', function (Blueprint $table) {
            $table->id();

            // Not a secret: the browser carries it to Google in the consent URL.
            $table->string('client_id')->nullable();

            /*
             * `text`, not `string`: these are stored through the encrypted cast,
             * which base64-expands a short secret past 255 bytes.
             */
            $table->text('client_secret')->nullable();
            $table->text('refresh_token')->nullable();

            $table->string('account_email')->nullable();
            $table->string('folder')->nullable();

            $table->timestamp('connected_at')->nullable();
            $table->timestamp('last_tested_at')->nullable();
            $table->text('last_test_error')->nullable();

            $table->foreignId('updated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('updated_by_name')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_drive_settings');
        Schema::dropIfExists('backup_runs');
        Schema::dropIfExists('backup_settings');
    }
};
