<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Backups\GoogleDriveFilesystemFactory;
use App\Support\Roles;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;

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
