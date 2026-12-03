<?php

namespace App\Support\Deletion;

/**
 * A record that can say what else is using it.
 *
 * The declaration lives on the model, beside the relations it names, because
 * that is where the knowledge already is. What the declaration *means* lives
 * in DependencyInspector, so no module decides for itself whether a
 * soft-deleted child counts.
 */
interface DeclaresDependents
{
    /** @return list<Dependent> */
    public function dependents(): array;

    /** What this record is called in a sentence: 'division', 'role', 'account'. */
    public function dependencyNoun(): string;
}
