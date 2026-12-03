<?php

namespace App\Models;

use App\Support\Deletion\DeclaresDependents;
use App\Support\Deletion\Dependent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A section within a division.
 *
 * `code` and `name` are unique per division rather than globally: two
 * divisions may each run a "Records" section, and before those constraints
 * existed the same section could be created twice under one division, which
 * quietly split that office's staff and audit rows between two rows.
 */
class Section extends Model implements DeclaresDependents
{
    use HasFactory, SoftDeletes;

    protected $fillable = ['division_id', 'code', 'name', 'description'];

    /**
     * @return BelongsTo<Division, $this>
     */
    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class);
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeMatching(Builder $query, string $term): Builder
    {
        return $query->when($term !== '', fn (Builder $query) => $query->where(
            fn (Builder $query) => $query
                ->where('name', 'like', "%{$term}%")
                ->orWhere('code', 'like', "%{$term}%")
        ));
    }

    /**
     * What still uses this section.
     *
     * Staff block: `users.section_id` nulls, so deleting a section people
     * are recorded in would quietly empty that column for all of them. The
     * section's own division is its parent, not its dependent.
     *
     * The audit tables are deliberately absent, for the reason given on
     * Division::dependents(): history is not a dependency.
     */
    public function dependents(): array
    {
        return [
            new Dependent('Staff accounts', fn () => $this->users()),
            new Dependent(
                'File and folder shares to this section',
                fn () => ItemShare::query()->where('section_id', $this->getKey()),
                blocking: false,
                consequence: 'These grants end with the section. No file or folder is deleted.',
                nameColumn: 'shareable_type',
            ),
        ];
    }

    public function dependencyNoun(): string
    {
        return 'section';
    }
}
