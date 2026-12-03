<?php

namespace App\Support\Deletion;

/** One line of a breakdown: what uses the record, how many, and a few names. */
final readonly class DependencyEntry
{
    /** @param  list<string>  $examples */
    public function __construct(
        public string $label,
        public int $count,
        public int $live,
        public int $trashed,
        public array $examples,
        public bool $blocking,
        public ?string $consequence,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'label' => $this->label,
            'count' => $this->count,
            'live' => $this->live,
            'trashed' => $this->trashed,
            'examples' => $this->examples,
            'blocking' => $this->blocking,
            'consequence' => $this->consequence,
        ];
    }
}
