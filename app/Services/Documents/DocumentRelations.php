<?php

namespace App\Services\Documents;

use App\Enums\DocumentAction;
use App\Enums\DocumentRelation as Kind;
use App\Enums\FileAbility;
use App\Models\Document;
use App\Models\DocumentLog;
use App\Models\DocumentRelation;
use App\Models\User;
use App\Services\Access\AccessResolver;
use Illuminate\Http\Request;

/**
 * Making, reading and unmaking the links between documents.
 *
 * One place, because a relation has two ends and every question about it has
 * to be asked from both — which is exactly the shape that becomes two
 * implementations if it is written at the call sites.
 *
 * ## A relation is a reading, and it is resolved per end
 *
 * The panel on a document lists what it is related to, and a reader who may
 * open *this* document has no claim on the other one. So every row is put
 * through `AccessResolver` before it is rendered: a reader who may not open
 * the far document is told its tracking code and the kind of relation, and
 * nothing else — no title, no uploader, no type. That is the same line the
 * refusal page draws, and for the same reason: the code is the handle
 * somebody quotes to ask, and the title is the disclosure.
 *
 * Withholding the row entirely was the alternative and it is worse. A
 * document that says "superseded by 〈nothing〉" is indistinguishable from one
 * that is current, which is the one fact a reader acting on a document most
 * needs — and the code alone gives them something to ask about.
 *
 * ## Making one is a statement about *your* document
 *
 * It is gated on `owns()` for the near end and on *readability* for the far
 * end. Requiring ownership of both would mean a reply can only be filed by
 * whoever filed the memo it answers, which is the opposite of how a reply
 * works; requiring nothing of the far end would let somebody attach a
 * sentence to a document they cannot see, which is a way to learn that a
 * tracking code exists.
 */
final class DocumentRelations
{
    public function __construct(private readonly AccessResolver $access) {}

    /**
     * Relate one document to another, and record it on both trails.
     *
     * The trail rows are the reason this writes two: the relation itself is
     * stored once, but *both* documents have had something said about them,
     * and a reader of the far document who is never told it was superseded
     * learns it from nowhere.
     */
    public function relate(Document $from, Document $to, Kind $kind, User $actor, ?Request $request = null): DocumentRelation
    {
        $relation = DocumentRelation::query()->firstOrCreate([
            'from_document_id' => $from->id,
            'to_document_id' => $to->id,
            'kind' => $kind->value,
        ], [
            'created_by' => $actor->id,
            'created_by_name' => $actor->name,
        ]);

        // `firstOrCreate` on an existing pair is a no-op, and must not write
        // a second pair of trail rows saying it happened again.
        if (! $relation->wasRecentlyCreated) {
            return $relation;
        }

        DocumentLog::record($from, DocumentAction::Related, $actor, $kind->label().' '.$to->code, $request?->ip());
        DocumentLog::record($to, DocumentAction::Related, $actor, $kind->inverseLabel().' '.$from->code, $request?->ip());

        return $relation;
    }

    public function unrelate(DocumentRelation $relation, User $actor, ?Request $request = null): void
    {
        $from = $relation->from;
        $to = $relation->to;

        $relation->delete();

        if ($from && $to) {
            DocumentLog::record($from, DocumentAction::Unrelated, $actor, 'No longer: '.$relation->kind->label().' '.$to->code, $request?->ip());
            DocumentLog::record($to, DocumentAction::Unrelated, $actor, 'No longer: '.$relation->kind->inverseLabel().' '.$from->code, $request?->ip());
        }
    }

    /**
     * Everything related to this document, from both ends, as the viewer may
     * see it.
     *
     * @return list<array<string, mixed>>
     */
    public function forDocument(Document $document, ?User $viewer): array
    {
        $outgoing = DocumentRelation::query()
            ->where('from_document_id', $document->id)
            ->with('to')
            ->get()
            ->map(fn (DocumentRelation $relation): array => $this->describe(
                $relation, $relation->to, $relation->kind->label(), $viewer,
            ));

        $incoming = DocumentRelation::query()
            ->where('to_document_id', $document->id)
            ->with('from')
            ->get()
            ->map(fn (DocumentRelation $relation): array => $this->describe(
                $relation, $relation->from, $relation->kind->inverseLabel(), $viewer,
            ));

        return $outgoing->concat($incoming)
            ->filter()
            ->sortBy('label')
            ->values()
            ->all();
    }

    /**
     * Is this document superseded by one the viewer can be told about?
     *
     * Asked separately from the list because it is the one relation that
     * changes how the document itself should be read, and the page states it
     * at the top rather than leaving somebody to find it in a panel.
     */
    public function supersededBy(Document $document, ?User $viewer): ?array
    {
        foreach ($this->forDocument($document, $viewer) as $relation) {
            if ($relation['kind'] === Kind::Supersedes->value && $relation['incoming']) {
                return $relation;
            }
        }

        return null;
    }

    /**
     * One row, as much of it as this reader may be told.
     *
     * @return array<string, mixed>|null
     */
    private function describe(DocumentRelation $relation, ?Document $other, string $label, ?User $viewer): ?array
    {
        if (! $other) {
            return null;
        }

        $readable = $this->access->allows($viewer, $other, FileAbility::View);

        return [
            'id' => $relation->id,
            'kind' => $relation->kind->value,
            'label' => $label,
            'icon' => $relation->kind->icon(),
            // Every row is a door, readable or not. A reader who may open
            // the far document lands on it; one who may not lands on the
            // refusal, which is the page that carries the ask — so the row
            // that tells somebody a document exists is the same row that
            // lets them do something about it. It discloses nothing the row
            // does not already show: the URL is the tracking code, which is
            // printed beside it precisely so it can be quoted.
            'url' => route('documents.view', ['code' => $other->code]),
            'incoming' => $relation->to_document_id === $other->id ? false : true,
            'code' => $other->code,
            // Withheld from somebody who may not open the far document. The
            // code is the handle to ask with; the title is the disclosure.
            'title' => $readable ? $other->title : null,
            'readable' => $readable,
            'by' => $relation->created_by_name,
        ];
    }
}
