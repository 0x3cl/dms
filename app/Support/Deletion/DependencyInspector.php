<?php

namespace App\Support\Deletion;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * What is using this record — asked once, answered the same way everywhere.
 *
 * Each model declares its own dependents; this class decides what a
 * declaration *means*. Three of those decisions are the whole point of it
 * being one class:
 *
 * **A soft-deleted child is counted, never hidden.** Every one of these
 * relations applies the soft-delete scope by default, so a division holding
 * nothing but closed accounts read as empty — and `sections.division_id`
 * cascades, so a force delete would take a trashed section with it and say
 * nothing. Counting them here is what makes the breakdown true.
 *
 * **But a trashed-only child does not block.** There is no trash screen for
 * a division or a section, so a parent blocked by a row nobody can see and
 * nobody can restore is a parent nobody can ever delete. The count is stated,
 * marked "(deleted)", and the delete goes ahead — the cascade it guards
 * against fires on a force delete, which nothing in this application does.
 *
 * **History is not a dependency.** `activity_logs`, `document_logs`,
 * `document_downloads` and `access_requests` all point at these records and
 * none of them is declared, because every one is `nullOnDelete` beside a name
 * snapshot: an audit row outliving its division is the schema working, not an
 * obstacle to clearing the org chart. Do not add them.
 */
class DependencyInspector
{
    /** Three names, because a modal listing fourteen is a modal nobody reads. */
    private const EXAMPLES = 3;

    public function inspect(Model $subject): DependencyReport
    {
        $declaration = $this->declarationFor($subject);
        $entries = [];

        foreach ($declaration->dependents() as $dependent) {
            $entry = $this->measure($dependent);

            // A dependent nothing points at is not news.
            if ($entry->count > 0) {
                $entries[] = $entry;
            }
        }

        // Blocking first, then the largest: the reason a delete was refused
        // has to be the first thing read.
        usort($entries, fn (DependencyEntry $a, DependencyEntry $b) => [$b->blocking, $b->count] <=> [$a->blocking, $a->count]);

        return new DependencyReport(
            subjectName: $this->nameOf($subject),
            noun: $declaration->dependencyNoun(),
            entries: $entries,
        );
    }

    private function measure(Dependent $dependent): DependencyEntry
    {
        $live = $this->countOf($dependent, withTrashed: false);
        $total = $this->countOf($dependent, withTrashed: true);
        $trashed = max(0, $total - $live);

        return new DependencyEntry(
            label: $dependent->label,
            count: $total,
            live: $live,
            trashed: $trashed,
            examples: $this->examplesFor($dependent, $live),
            // A trashed-only dependent is stated, not enforced: see the class
            // docblock.
            blocking: $dependent->blocking && $live > 0,
            consequence: $dependent->consequence,
        );
    }

    private function countOf(Dependent $dependent, bool $withTrashed): int
    {
        $query = $this->queryFor($dependent, $withTrashed);

        return $query === null ? 0 : (int) $query->count();
    }

    /** @return list<string> */
    private function examplesFor(Dependent $dependent, int $live): array
    {
        $query = $this->queryFor($dependent, withTrashed: true);

        if ($query === null) {
            return [];
        }

        $model = $query->getModel();
        $table = $model->getTable();
        $soft = $this->softDeletes($model);

        // Live rows first, so three examples of a hundred are three names
        // somebody can still act on.
        if ($soft) {
            $query->orderByRaw("{$table}.".$model->getDeletedAtColumn().' is null desc');
        }

        $rows = $query->limit(self::EXAMPLES)->get();

        return $rows->map(function (Model $row) use ($dependent, $soft): string {
            $name = (string) ($row->getAttribute($dependent->nameColumn) ?? '');
            $name = $name === '' ? 'Untitled' : $name;

            return $soft && $row->getAttribute($row->getDeletedAtColumn()) !== null
                ? $name.' (deleted)'
                : $name;
        })->values()->all();
    }

    /**
     * The declared query, with the soft-delete scope lifted when asked.
     *
     * Lifted here and nowhere else, so a module cannot forget it.
     */
    private function queryFor(Dependent $dependent, bool $withTrashed): ?Builder
    {
        $source = ($dependent->query)();

        $query = match (true) {
            $source instanceof Relation => $source->getQuery(),
            $source instanceof Builder => $source,
            default => null,
        };

        if ($query === null) {
            return null;
        }

        if ($withTrashed && $this->softDeletes($query->getModel())) {
            $query->withTrashed();
        }

        return $query;
    }

    private function softDeletes(Model $model): bool
    {
        return in_array(SoftDeletes::class, class_uses_recursive($model), true);
    }

    private function declarationFor(Model $subject): DeclaresDependents
    {
        if ($subject instanceof DeclaresDependents) {
            return $subject;
        }

        // A model this application does not own — Spatie's Role — cannot
        // carry the contract, so its declaration is a class of its own
        // rather than a subclass of somebody else's model.
        return Deletable::declarationFor($subject);
    }

    private function nameOf(Model $subject): string
    {
        $name = (string) ($subject->getAttribute('name') ?? '');

        return $name === '' ? 'This record' : $name;
    }
}
