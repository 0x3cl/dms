<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Backups\GoogleDriveFilesystemFactory;
use App\Support\Roles;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // SUPERADMIN is allowed everything without being enumerated.
        //
        // Returning null rather than false on a miss is the whole point: false
        // would be a verdict and would stop every other gate, policy and
        // permission check from ever being consulted.
        Gate::before(function (User $user): ?bool {
            return $user->hasRole(Roles::SUPERADMIN) ? true : null;
        });

        /*
         * What a password has to be, stated once.
         *
         * Every one of the five places a password is set — the account page,
         * a reset by email, the Users module's create and set-password forms,
         * and the password confirmation — already validates with
         * `Password::defaults()`, so the policy is raised in all of them from
         * here. That is why there is no `PasswordPolicy` class and no
         * settings row: the framework already has the one place.
         *
         * Ten characters with both cases and a digit, and deliberately no
         * symbol requirement — the usual result of demanding one is a `!` at
         * the end of a word, which adds a character of entropy and a support
         * call, where two more characters of length add far more.
         *
         * `uncompromised()` is deliberately **not** on. It asks
         * haveibeenpwned over the network: it fails open when there is no
         * route out, which is the normal state of this application's office
         * LAN, so the rule would be silently absent exactly where nobody
         * could tell — and it would put a network round trip in the middle of
         * every password change on a connection that may not have one.
         */
        Password::defaults(fn () => Password::min(10)->mixedCase()->numbers());

        /*
         * The off-site backup mirror's disk.
         *
         * Registered rather than configured, because its credentials are a
         * database row an administrator connects through an OAuth consent
         * screen — not env, which is where a service account's key would have
         * lived if a service account could write to a personal Drive at all
         * (it cannot; see App\Models\GoogleDriveSetting).
         *
         * The closure is the point: **nothing here runs until something
         * actually resolves `Storage::disk('google')`**. So an install with no
         * Google account connected never builds a client, never reads the row,
         * and never touches the Google library — and `Storage::fake('google')`
         * replaces the disk before this is ever reached, which is what lets a
         * test pair a connected settings row with a local filesystem.
         */
        Storage::extend('google', function ($app, array $config) {
            return $app->make(GoogleDriveFilesystemFactory::class)->make($config);
        });
    }
}
