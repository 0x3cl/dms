<?php

namespace App\Http\Controllers;

use App\Enums\DocumentRelation as Kind;
use App\Enums\FileAbility;
use App\Models\Document;
use App\Models\DocumentRelation;
use App\Services\Access\AccessResolver;
use App\Services\Documents\DocumentRelations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Saying that one document stands thus to another.
 *
 * ## Two different gates, for the two ends
 *
 * The near document needs `owns()`: a relation is a statement filed against
 * it, and it appears on its page and in its trail. The far document needs
 * only that this reader may **open** it — because requiring ownership of
 * both would mean a reply can be filed only by whoever filed the memo it
 * answers, which is the opposite of how a reply works, and requiring nothing
 * would make this a way to discover that a tracking code exists.
 *
 * ## A code that cannot be reached answers as a code that is not there
 *
 * One message for "no such document" and for "not yours to see", identically
 * — the same rule the access-request endpoint follows, and for the same
 * reason: anything else turns this form into an oracle over the series.
 *
 * ## No module permission of its own
 *
 * It rides on `documents.write`, which already names correcting what a
 * document says about itself. A `relations.*` would be a checkbox granting
 * somebody the ability to relate documents they do not own, which `owns()`
 * refuses anyway — a permission that gates nothing is the thing
 * `App\Support\Modules` exists to keep out.
 */
class DocumentRelationController extends Controller
{
    public function __construct(
        private readonly DocumentRelations $relations,
        private readonly AccessResolver $access,
    ) {}

    public function store(Request $request, Document $document): RedirectResponse
    {
        abort_unless($this->owns($request, $document), 404);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'kind' => ['required', Rule::in(array_column(Kind::cases(), 'value'))],
        ]);

        if (strcasecmp(trim($validated['code']), $document->code) === 0) {
            throw ValidationException::withMessages([
                'code' => 'A document cannot be related to itself.',
            ]);
        }

        $other = Document::query()->where('code', trim($validated['code']))->first();

        // Identical for "no such code" and "not yours to see". See above.
        if (! $other || ! $this->access->allows($request->user(), $other, FileAbility::View)) {
            throw ValidationException::withMessages([
                'code' => 'No document with that tracking code is open to you.',
            ]);
        }

        $this->relations->relate($document, $other, Kind::from($validated['kind']), $request->user(), $request);

        return back()->with('success', 'Linked to '.$other->code.'.');
    }

    /**
     * Unmake one, from either end.
     *
     * Either end, deliberately: a relation is one row and two sentences, and
     * the person who most wants to take down "superseded by X" is often
     * standing at the superseded document. Both ends are owners of their own
     * document, which is the claim being asked for.
     */
    public function destroy(Request $request, Document $document, DocumentRelation $relation): RedirectResponse
    {
        abort_unless($this->owns($request, $document), 404);
        abort_unless(
            $relation->from_document_id === $document->id || $relation->to_document_id === $document->id,
            404,
        );

        $this->relations->unrelate($relation, $request->user(), $request);

        return back()->with('success', 'Link removed.');
    }

    /**
     * The uploader.
     *
     * `FileAbility::Manage` through the resolver, which is the **same call**
     * `DocumentController::owns()` makes — not a second statement of the
     * rule. Editing and deleting a document are already decided there, and
     * saying what a document is related to is an edit of the record.
     */
    private function owns(Request $request, Document $document): bool
    {
        return $this->access->allows($request->user(), $document, FileAbility::Manage);
    }
}
