<?php

namespace App\Enums;

/**
 * How one document stands to another.
 *
 * Four kinds, each stored as a slug with its wording read off the case —
 * the same arrangement `DocumentAction` has, and for the same reason:
 * correcting a sentence next year must not mean rewriting rows already
 * written.
 *
 * **Every kind states both readings.** A relation is directed, so a single
 * row is two sentences depending on which end you are standing at, and the
 * pair is declared here rather than inferred — `inverseLabel()` is not
 * "label with the words reversed", it is a different sentence about a
 * different document, and the one place to keep them in step is beside each
 * other.
 *
 * `Relates` is the deliberately vague one and it earns its place: the office
 * will have a connection in mind that none of the other three names, and
 * without a general kind the answer is somebody typing it into a title
 * again — which is the practice this whole table replaces.
 */
enum DocumentRelation: string
{
    case Replies = 'replies_to';
    case Supersedes = 'supersedes';
    case Attaches = 'attaches';
    case Relates = 'relates_to';

    /** Read from the document the relation was made *on*. */
    public function label(): string
    {
        return match ($this) {
            self::Replies => 'Replies to',
            self::Supersedes => 'Supersedes',
            self::Attaches => 'Covers',
            self::Relates => 'Related to',
        };
    }

    /** Read from the document at the other end. */
    public function inverseLabel(): string
    {
        return match ($this) {
            self::Replies => 'Answered by',
            self::Supersedes => 'Superseded by',
            self::Attaches => 'Covered by',
            self::Relates => 'Related to',
        };
    }

    /**
     * The symbol the row is drawn with.
     *
     * Here rather than in the page, for the reason the wording is here: the
     * column stores a slug and everything read off it — both sentences and
     * the symbol — belongs beside the case, so a page cannot quietly draw a
     * kind the enum does not know about. One symbol per *kind* and not per
     * direction, because a reply and the answer to it are two readings of
     * one relation and drawing them differently would say they are two.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Replies => 'fa-solid fa-reply',
            self::Supersedes => 'fa-solid fa-layer-group',
            self::Attaches => 'fa-solid fa-paperclip',
            self::Relates => 'fa-solid fa-diagram-project',
        };
    }

    /**
     * The one kind that says something about whether a document is still
     * current. Read by the document page, which marks a superseded document
     * rather than leaving a reader to work it out from a list of links.
     */
    public function supersedes(): bool
    {
        return $this === self::Supersedes;
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(
            fn (self $kind): array => ['value' => $kind->value, 'label' => $kind->label()],
            self::cases(),
        );
    }
}
