<?php

namespace App\Models;

use App\Enums\DocumentAction;
use App\Models\Concerns\HasPublicId;
use App\Support\Deletion\DeclaresDependents;
use App\Support\Deletion\Dependent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Spatie\Permission\Traits\HasRoles;

/**
 * Sign-in is by `employee_id`, not email (see LoginRequest). `email` is
 * nullable and exists only so the password-reset broker has something to look
 * a user up by.
 *
 * The `division_name` / `section_name` string columns are gone: they were an
 * unmaintained second copy of what `division_id` / `section_id` already say,
 * and a rename updated one of the two. Where a historical office name matters
 * it is snapshotted onto the audit row (`document_logs.division_name`), not
 * carried on the account.
 *
 * Access is role-based (spatie/laravel-permission). A user holds exactly one
 * role; permissions are named "{module}.{action}" and the whole vocabulary
 * lives in App\Support\Modules. SUPERADMIN is short-circuited to allowed by
 * the `Gate::before` hook in AppServiceProvider, so it is never enumerated.
 *
 * A direct per-user grant (spatie's `model_has_permissions`) adds to the
 * role's set and never subtracts from it — see documentation/modules/roles.md.
 */
class User extends Authenticatable implements DeclaresDependents
{
    use HasFactory, HasPublicId, HasRoles, Notifiable, SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'public_id',
        'employee_id',
        'first_name',
        'last_name',
        'name',
        'email',
        'email_notifications', 'storage_quota_bytes',
        'division_id',
        'section_id',
        'profile_image',
        'avatar_seed',
        'password',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        // The shared secret *is* a credential and the recovery codes are
        // passwords by another name, so neither may ever be serialised into
        // a page's props by something that forgot to select narrowly.
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'email_notifications' => 'boolean',
            /*
             * Encrypted at the model rather than at the column, so a value
             * cannot reach the database in the clear by way of a writer that
             * did not know to encrypt it. `APP_KEY` is therefore what these
             * rest under — the same key the Cloud Backup credentials rest
             * under, and the same consequence: restored under a different
             * key, everybody re-enrols.
             */
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Division, $this>
     */
    /**
     * Accounts still bind by primary key.
     *
     * HasPublicId is here for the `public_id` column — every file URL carries
     * its owner's — not to change how a `{user}` route parameter resolves.
     * Switching it would silently repoint any existing route that binds an
     * account, so the opaque identifier is used where it is needed (file URLs,
     * cross-user browsing) and named explicitly.
     */
    public function getRouteKeyName(): string
    {
        return 'id';
    }

    /**
     * Keeps `name` equal to the two halves it is assembled from.
     *
     * `name` is a stored column rather than an accessor because it is read
     * from far outside this model: every audit snapshot takes a copy of it
     * (`document_logs.actor_name`, `document_downloads.user_name`), every
     * folder and file records its owner's (`files.owner_name`), and the
     * download register searches it in SQL. Those readers must keep working
     * without knowing that a name has parts, and a query cannot call an
     * accessor.
     *
     * So this is the one place the two are reconciled, on `saving` rather than
     * in a controller — an importer, a console command and a seeder all write
     * accounts too, and none of them should have to remember.
     */
    protected static function booted(): void
    {
        static::saving(function (self $user): void {
            if ($user->isDirty(['first_name', 'last_name'])) {
                $user->name = $user->fullName();
            }
        });
    }

    /**
     * The two halves joined, which is what `name` holds.
     */
    public function fullName(): string
    {
        return trim(trim((string) $this->first_name).' '.trim((string) $this->last_name));
    }

    /**
     * The Users screen's search.
     *
     * `name` is searched alongside the two halves it is built from, so a query
     * spanning both ("Dela Cruz") matches even though neither column holds it
     * whole.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeMatching(Builder $query, string $term): Builder
    {
        if ($term === '') {
            return $query;
        }

        return $query->where(function (Builder $query) use ($term) {
            $query->where('first_name', 'like', "%{$term}%")
                ->orWhere('last_name', 'like', "%{$term}%")
                ->orWhere('name', 'like', "%{$term}%")
                ->orWhere('employee_id', 'like', "%{$term}%")
                ->orWhere('email', 'like', "%{$term}%");
        });
    }

    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class);
    }

    /**
     * @return BelongsTo<Section, $this>
     */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /**
     * Documents this user uploaded.
     *
     * @return HasMany<Document, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /**
     * Documents shared with this user as a named recipient of a private upload.
     *
     * @return BelongsToMany<Document, $this>
     */
    public function receivedDocuments(): BelongsToMany
    {
        return $this->belongsToMany(Document::class, 'document_recipients')
            ->withPivot('notified_at', 'revoked_at', 'revoked_by')
            // A viewer who has been taken off keeps their row, because the
            // removal is part of the record — but the tab is "what can I
            // open", so it reads the live list. See Document::recipients().
            ->wherePivotNull('revoked_at')
            ->withTimestamps();
    }

    /**
     * Trail entries this user is the actor on.
     *
     * @return HasMany<DocumentLog, $this>
     */
    public function documentLogs(): HasMany
    {
        return $this->hasMany(DocumentLog::class, 'actor_id');
    }

    /**
     * @return HasMany<DocumentDownload, $this>
     */
    public function documentDownloads(): HasMany
    {
        return $this->hasMany(DocumentDownload::class);
    }

    /**
     * The ids of documents this user has taken delivery of — one query, run by
     * the dashboard for both its count and its recent list.
     *
     * @return Collection<int, int>
     */
    public function deliveredDocumentIds(): Collection
    {
        return $this->documentLogs()
            ->whereIn('action', DocumentAction::deliveryValues())
            ->distinct()
            ->pluck('document_id');
    }

    /**
     * The channel this account's notifications are broadcast on.
     *
     * Laravel's default is `App.Models.User.{id}`. Named plainly here so
     * `routes/channels.php` reads as a list of this app's channels rather
     * than one framework-shaped name among three of ours — and so the
     * authorization callback and the subscriber cannot drift apart over a
     * namespace change.
     */
    public function receivesBroadcastNotificationsOn(): string
    {
        return 'users.'.$this->id;
    }

    /**
     * What this account still holds — advisory, never blocking.
     *
     * Closing an account must never delete a document, so nothing here
     * refuses. What these entries do is make the cost of the choice visible
     * on the screen that asks for it: leaving storage with a closed account
     * is a real answer with a real consequence — nobody can sign in as it,
     * so its files are reachable only through Browse Storage — and that
     * cost was previously invisible behind a blank picker.
     *
     * Every count is over trashed rows too, because an account whose items
     * are all in its own trash still holds them, and reporting nothing
     * would close it with no choice offered at all.
     */
    /**
     * How a closed account is named, everywhere it is named.
     *
     * "(closed account)" rather than "deleted": a soft-deleted account
     * still exists, still owns its files, and Browse Storage lists them
     * under this very label so they do not read as destroyed. Saying
     * "deleted" would contradict the one promise that screen makes.
     *
     * This is the string, in one place, because it was written by hand in
     * three — and one of those three said "Deleted account", which was the
     * drift this prevents.
     */
    public const CLOSED_SUFFIX = '(closed account)';

    /**
     * May this account be emailed about something that happened?
     *
     * Two conditions, and the first is the one easily forgotten: `email` is
     * **nullable** here, because an account signs in with its employee ID and
     * only needs an address to reset its own password. A great many accounts
     * will never have one, and the bell is still their notification.
     *
     * A closed account is excluded. Its notifications go on being written —
     * the rows are history — but mailing somebody who can no longer sign in
     * invites them to follow a link to a login they will never pass.
     */
    public function wantsEmail(): bool
    {
        return filled($this->email)
            && $this->email_notifications !== false
            && $this->deleted_at === null;
    }

    /** Is a second factor in force for this account? */
    public function hasTwoFactor(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    /** The name to show, qualified when the account can no longer sign in. */
    public function displayName(): string
    {
        return $this->trashed()
            ? $this->name.' '.self::CLOSED_SUFFIX
            : (string) $this->name;
    }

    public function dependents(): array
    {
        return [
            new Dependent(
                'Folders',
                fn () => Folder::query()->where('user_id', $this->getKey())->where('is_root', false),
                blocking: false,
                consequence: 'Nothing is deleted. Hand them over, or leave them with the closed account.',
            ),
            new Dependent(
                'Files',
                fn () => File::query()->where('user_id', $this->getKey()),
                blocking: false,
                consequence: 'Nothing is deleted. Hand them over, or leave them with the closed account.',
            ),
            new Dependent(
                'Tracked documents',
                fn () => Document::query()->where('user_id', $this->getKey()),
                blocking: false,
                consequence: 'These stay on the register and keep opening. Who uploaded them does not change.',
                nameColumn: 'title',
            ),
        ];
    }

    public function dependencyNoun(): string
    {
        return 'account';
    }
}
