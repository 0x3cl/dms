<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The one row holding the Google account archives are mirrored to.
 *
 * ## An OAuth client and a refresh token, not a service account
 *
 * The obvious implementation is a service-account key: a JSON file, no consent
 * screen, nothing to renew. It does not work, and the way it fails is
 * expensive — a service account owns **no Drive storage of its own**, so every
 * upload is refused with `storageQuotaExceeded` unless there is a Workspace
 * Shared Drive to write into. An office with ordinary Google accounts has no
 * such thing.
 *
 * So this acts *as* the account: an OAuth client, and the refresh token a
 * one-time consent hands back. The cost is a consent screen an administrator
 * walks through once, and a credential this application is then holding — which
 * is why both secrets are encrypted, hidden from serialization, and never put in
 * an Inertia prop.
 *
 * ## A rotated APP_KEY must not take this page down
 *
 * A secret encrypted under a key that has since been rotated cannot be
 * decrypted, and the cast throws when something reads it. Both predicates below
 * swallow that and answer **"not set up"**, because the alternative is a 500 on
 * this page *and* on the Backups page — so rotating a key would take the backup
 * module offline rather than merely disconnecting an account.
 */
class GoogleDriveSetting extends Model
{
    protected $fillable = [
        'client_id', 'client_secret', 'refresh_token', 'account_email',
        'folder', 'connected_at', 'last_tested_at', 'last_test_error',
        'updated_by_id', 'updated_by_name',
    ];

    /** Neither secret is ever serialized, by any path. */
    protected $hidden = ['client_secret', 'refresh_token'];

    protected $casts = [
        'client_secret' => 'encrypted',
        'refresh_token' => 'encrypted',
        'connected_at' => 'datetime',
        'last_tested_at' => 'datetime',
    ];

    /** The one row, or an unsaved empty one so no caller has to branch. */
    public static function current(): self
    {
        return self::query()->orderBy('id')->first() ?? new self;
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_id');
    }

    /** Whether an OAuth client is on file, so a consent can be started. */
    public function hasClient(): bool
    {
        try {
            return ($this->client_id ?? '') !== '' && ($this->client_secret ?? '') !== '';
        } catch (DecryptException) {
            return false;
        }
    }

    /** Whether a copy could actually be attempted: a client *and* a consent. */
    public function isConfigured(): bool
    {
        try {
            return $this->hasClient() && ($this->refresh_token ?? '') !== '';
        } catch (DecryptException) {
            return false;
        }
    }

    /**
     * The folder a fresh install copies into, derived rather than typed.
     *
     * **The environment is part of the name on purpose.** Nothing else in a
     * backup's Drive path says where it came from, so a developer's laptop and
     * the production server pointed at one Google account would interleave their
     * archives with no way to tell them apart — and restoring the wrong one is
     * not a recoverable mistake.
     */
    public static function defaultFolder(): string
    {
        /*
         * `config('app.name')` is the product name once somebody has set it, but
         * an untouched install still reads 'Laravel', which is nobody's idea of
         * a backup folder.
         */
        $name = trim((string) config('app.name'));
        $name = ($name === '' || $name === 'Laravel') ? 'DocTrack' : $name;
        $environment = app()->environment();

        return $environment === 'production'
            ? "{$name} Backups"
            : "{$name} Backups ({$environment})";
    }

    /** The folder actually used: what was typed, or the derived default. */
    public function folderOrDefault(): string
    {
        $folder = trim((string) ($this->folder ?? ''), " \t\n\r\0\x0B/");

        return $folder !== '' ? $folder : self::defaultFolder();
    }

    /**
     * What the Cloud Backup page is allowed to see. **Never either secret.**
     *
     * The client id is here and is not a secret: the browser carries it to
     * Google in the consent URL, so withholding it from the page that builds
     * that URL would be theatre.
     *
     * @return array<string, mixed>
     */
    public function toSummaryArray(): array
    {
        return [
            'configured' => $this->isConfigured(),
            'has_client' => $this->hasClient(),
            'client_id' => $this->client_id,
            'account_email' => $this->account_email,
            'folder' => $this->folder,
            'default_folder' => self::defaultFolder(),
            'effective_folder' => $this->folderOrDefault(),
            'connected_at' => $this->connected_at?->toDateTimeString(),
            'last_tested_at' => $this->last_tested_at?->toDateTimeString(),
            'last_test_error' => $this->last_test_error,
            'updated_by' => $this->updated_by_name,
        ];
    }
}
