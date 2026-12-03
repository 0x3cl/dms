<?php

namespace App\Models;

use App\Support\Deletion\DeclaresDependents;
use App\Support\Deletion\Dependent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A division of the office. `code` is the short stable handle — it survives a
 * rename, which is what makes it safe to print or compare across systems —
 * and `name` is what people read.
 */
class Division extends Model implements DeclaresDependents
{
    use HasFactory, SoftDeletes;

    protected $fillable = ['code', 'name', 'description'];

    /**
     * @return HasMany<Section, $this>
     */
    public function sections(): HasMany
    {
        return $this->hasMany(Section::class);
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
     * What still uses this division.
     *
     * Sections and staff block, because `sections.division_id` cascades and
     * `users.division_id` nulls: the first would take an office's sections
     * with it, the second would quietly strip people of theirs. Shares do
     * not block — they cascade too, but no screen lists shares by division,
     * so refusing would be a dead end; the consequence is stated instead.
     *
     * The audit tables pointing here — `document_logs`, `activity_logs`,
     * `document_downloads`, `access_requests` — are deliberately absent.
     * Every one is `nullOnDelete` beside a name snapshot, so a row outliving
     * its division is the schema working as designed. History is not a
     * dependency; do not add them.
     */
    public function dependents(): array
    {
        return [
            new Dependent('Sections', fn () => $this->sections()),
            new Dependent('Staff accounts', fn () => $this->users()),
            new Dependent(
                'File and folder shares to this division',
                fn () => ItemShare::query()->where('division_id', $this->getKey()),
                blocking: false,
                consequence: 'These grants end with the division. No file or folder is deleted.',
                nameColumn: 'shareable_type',
            ),
        ];
    }

    public function dependencyNoun(): string
    {
        return 'division';
    }
}
