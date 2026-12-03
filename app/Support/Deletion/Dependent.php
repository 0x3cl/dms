<?php

namespace App\Support\Deletion;

use Closure;

/**
 * One thing that uses a record, as the record itself declares it.
 *
 * A descriptor and nothing else: it names a relationship in office
 * vocabulary and hands back a query. Whether that relationship *blocks* a
 * delete, whether its soft-deleted rows count, and how its names are read
 * out are all decided once by DependencyInspector, because a rule restated
 * per module is a rule that drifts per module.
 */
final readonly class Dependent
{
    /**
     * @param  string  $label  Plural, in the office's words: 'Sections', 'Staff accounts'.
     * @param  Closure():mixed  $query  A fresh builder or relation each time it is called.
     * @param  bool  $blocking  False where the delete is allowed and only has a consequence.
     * @param  string|null  $consequence  What happens to these rows. Required when not blocking.
     * @param  string  $nameColumn  The column the example names are read from.
     */
    public function __construct(
        public string $label,
        public Closure $query,
        public bool $blocking = true,
        public ?string $consequence = null,
        public string $nameColumn = 'name',
    ) {}
}
