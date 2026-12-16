<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Services\Documents\QrLabelService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A sheet of QR labels, for a printer.
 *
 * The register has always been able to produce one label at a time, from the
 * document's own page, which is right for a document filed on its own and
 * wrong for the thing an office actually does: a morning's intake is twenty
 * documents, and twenty trips through a page each ending at a print dialog is
 * the work this exists to remove.
 *
 * **Every label on the sheet is one the viewer could already print.** The
 * subjects are filtered through `owns()`, which is the same rule
 * `DocumentController::downloadQr()` applies — and it applies it for a
 * specific reason worth repeating here: a public document's label encodes its
 * **share link**, so a label is a bearer credential, and a route that drew one
 * for anybody who could name a code would be a quieter way to obtain a link
 * its uploader never sent. A code that is not theirs is dropped silently
 * rather than refused, so this page cannot be used to ask whether a code
 * exists.
 *
 * **The symbol is drawn inline, not fetched.** `QrLabelService::svg()` is the
 * same drawing the document page renders, from the same matrix, so a sheet
 * cannot come out looking different from the label somebody already stuck on a
 * folder. Twenty `<img>` tags against the stored PNGs would also be twenty
 * requests the print dialog may or may not have waited for — a half-drawn
 * sheet is worse than no sheet, because it is only noticed after the paper is
 * through the printer.
 */
class LabelSheetController extends Controller
{
    /** How many labels one request will draw. */
    public const MAX = 60;

    public function __construct(private readonly QrLabelService $qrLabels) {}

    public function index(Request $request): Response|RedirectResponse
    {
        $codes = collect(explode(',', $request->string('codes')->toString()))
            ->map(fn (string $code): string => trim($code))
            ->filter()
            ->unique()
            ->take(self::MAX);

        if ($codes->isEmpty()) {
            return to_route('documents.index')
                ->with('error', 'Choose the documents whose labels you want to print.');
        }

        $documents = Document::query()
            ->whereIn('code', $codes->all())
            ->where('user_id', $request->user()->id)
            ->with('documentType:id,name')
            ->get();

        return Inertia::render('documents/labels', [
            'labels' => $documents->map(fn (Document $document): array => [
                'code' => $document->code,
                'title' => $document->title,
                'type' => $document->documentType?->name ?? $document->type,
                'svg' => $this->qrLabels->svg($this->qrLabels->targetFor($document)),
                /*
                 * What the label does, per document rather than for the
                 * sheet. The office prints a mixed batch, and "scanning this
                 * opens the file for anyone" is true of one row and false of
                 * the next — a single sentence across the top would be wrong
                 * about half of them, which is the most expensive kind of
                 * wrong on a thing that gets stuck to a folder.
                 */
                'opensWithoutAccount' => $this->qrLabels->targetFor($document) !== $this->qrLabels->trackingUrl($document->code),
                'visibility' => $document->visibility->value,
                'visibilityLabel' => $document->visibility->label(),
            ])->values()->all(),
            // What was asked for and could not be drawn, as a count and never
            // as a list of codes: the ones that were dropped are documents
            // this reader does not own.
            'skipped' => $codes->count() - $documents->count(),
        ]);
    }
}
