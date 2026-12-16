<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;

/**
 * One attempt to sign in.
 *
 * Written through {@see SignInAttempt::record()} and nowhere else, which is
 * the convention `DocumentLog::record()` and `ActivityLog::record()` already
 * establish: one place builds the row, so every writer produces the same
 * shape and a column added later has one call site to teach.
 */
class SignInAttempt extends Model
{
    protected $fillable = [
        'user_id', 'identifier', 'succeeded', 'ip_address', 'user_agent', 'occurred_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'succeeded' => 'boolean',
            'occurred_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Record an attempt.
     *
     * The identifier is stored **as typed**: on a failure it is the only
     * thing there is, and resolving it would throw away the case worth
     * keeping. Nothing derived from the password is stored — not a length,
     * not a prefix — because an audit row that narrows a credential is a way
     * to attack it by reading the report written to protect it.
     *
     * The user agent is bounded rather than trusted: it is a header, so its
     * length is whatever the client sends.
     */
    public static function record(Request $request, string $identifier, bool $succeeded, ?User $user = null): self
    {
        return self::create([
            'user_id' => $user?->id,
            'identifier' => mb_substr($identifier, 0, 255),
            'succeeded' => $succeeded,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 512) ?: null,
            'occurred_at' => now(),
        ]);
    }

    /**
     * @param  Builder<SignInAttempt>  $query
     * @return Builder<SignInAttempt>
     */
    public function scopeFor(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }
}
