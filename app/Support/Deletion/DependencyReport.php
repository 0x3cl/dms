<?php

namespace App\Support\Deletion;

/**
 * What uses a record, ready for the dialog and for the refusal.
 *
 * The dialog and the server's own refusal read the same report, so the
 * sentence somebody is shown before they press Delete and the sentence they
 * get if they press it anyway are built from one set of numbers.
 */
final readonly class DependencyReport
{
    /** @param  list<DependencyEntry>  $entries */
    public function __construct(
        public string $subjectName,
        public string $noun,
        public array $entries,
    ) {}

    public function blocked(): bool
    {
        return $this->blocking() !== [];
    }

    /** @return list<DependencyEntry> */
    public function blocking(): array
    {
        return array_values(array_filter($this->entries, fn (DependencyEntry $e) => $e->blocking));
    }

    /** @return list<DependencyEntry> */
    public function advisory(): array
    {
        return array_values(array_filter($this->entries, fn (DependencyEntry $e) => ! $e->blocking));
    }

    /**
     * The one-line refusal.
     *
     * Named counts rather than "is still in use", because the next question
     * is always "used by what?" and the answer is already in hand.
     */
    public function summary(): string
    {
        $blocking = $this->blocking();

        if ($blocking === []) {
            return "{$this->subjectName} can be deleted.";
        }

        /*
         * The live count, not the total. A trashed child is counted in the
         * breakdown so the picture is complete, but it is not what refused
         * the delete — saying "3 sections" where two of them block and one
         * is in a trash with no screen would send somebody looking for a
         * section that is not there.
         */
        $parts = array_map(
            fn (DependencyEntry $e) => $e->live.' '.mb_strtolower($e->label),
            $blocking,
        );

        return "{$this->subjectName} cannot be deleted because it is still used by: "
            .$this->sentenceList($parts).'.';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'subject' => ['name' => $this->subjectName, 'noun' => $this->noun],
            'blocked' => $this->blocked(),
            'dependencies' => array_map(fn (DependencyEntry $e) => $e->toArray(), $this->entries),
            'summary' => $this->summary(),
        ];
    }

    /** @param  list<string>  $parts */
    private function sentenceList(array $parts): string
    {
        if (count($parts) === 1) {
            return $parts[0];
        }

        $last = array_pop($parts);

        return implode(', ', $parts).' and '.$last;
    }
}
