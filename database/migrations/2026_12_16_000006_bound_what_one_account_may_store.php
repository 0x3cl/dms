<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A ceiling on what one account may occupy.
 *
 * Two columns, because the question has two scales. `upload_settings` is the
 * office's one policy row, so the institute-wide default belongs there beside
 * every other limit an administrator edits; `users.storage_quota_bytes` is the
 * exception for the one account that genuinely needs more — or less — than the
 * rest.
 *
 * Both are nullable or zero-meaning-unlimited, and **unlimited is the default**,
 * because a quota nobody has set must not arrive as a refusal: this ships into
 * installs whose users already hold more than any number somebody would type.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('upload_settings', function (Blueprint $table) {
            // 0 = no ceiling. Not nullable: there is exactly one row and the
            // form always posts a value.
            $table->unsignedBigInteger('default_quota_bytes')->default(0)->after('max_files_per_upload');
        });

        Schema::table('users', function (Blueprint $table) {
            // null = whatever the policy says. A real 0 here is an override
            // meaning "unlimited for this one account", which is why this is
            // nullable rather than defaulting to 0.
            $table->unsignedBigInteger('storage_quota_bytes')->nullable()->after('avatar_seed');
        });
    }

    public function down(): void
    {
        Schema::table('upload_settings', function (Blueprint $table) {
            $table->dropColumn('default_quota_bytes');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('storage_quota_bytes');
        });
    }
};
