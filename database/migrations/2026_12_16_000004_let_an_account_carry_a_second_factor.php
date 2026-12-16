<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A second factor, per account.
 *
 * The account that administers this application can read every document the
 * institute has filed, and the only thing between a stranger and it was a
 * password — on a system with no email verification, where an administrator
 * sets other people's passwords by hand.
 *
 * **It is opt-in for everybody, including SUPERADMIN.** The tempting rule is
 * to require it of the administrator, and it is wrong in a specific way on
 * *this* installation: there is one such account on a fresh seed, it is the
 * only account that can create others, and a requirement it cannot satisfy —
 * a phone that is lost, reset, or simply not to hand on the morning somebody
 * provisions the server — locks the institute out of its own register with
 * no second administrator to let them back in. The account page nudges
 * instead, which is a sentence somebody can act on rather than a door they
 * cannot open.
 *
 * Three columns, and two of them are encrypted at the model rather than here:
 * the shared secret **is** the credential, and recovery codes are passwords
 * by another name. The schema's part is to make them text and nullable; the
 * cast is where they are protected, so a value cannot reach the column
 * unencrypted by some writer that forgot.
 *
 * `two_factor_confirmed_at` is what separates "enrolled" from "half way
 * through enrolling", and it is the only one of the three that anything
 * branches on. Without it, a secret generated and never proved — because the
 * person closed the tab before their authenticator ever agreed — would lock
 * them out at the next sign-in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('two_factor_secret')->nullable()->after('password');
            $table->text('two_factor_recovery_codes')->nullable()->after('two_factor_secret');
            $table->timestamp('two_factor_confirmed_at')->nullable()->after('two_factor_recovery_codes');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']);
        });
    }
};
