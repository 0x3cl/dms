<?php

namespace App\Http\Controllers;

use App\Enums\EditorFormat;
use App\Enums\FileAbility;
use App\Http\Middleware\HoldTheOpenEditor;
use App\Models\File;
use App\Models\FileEditorImage;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Documents\DocumentRegistrar;
use App\Services\Documents\SpreadsheetConverter;
use App\Services\Documents\WordDocumentConverter;
use App\Services\Files\DocumentEditor;
use App\Services\Files\FileStorage;
use App\Services\Files\UploadPolicy;
use App\Support\EditorGrid;
use App\Support\EditorHtml;
use App\Support\FileTypes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * The document editor: a page of its own, and two ways to save from it.
 *
 * ## Why this is a page and not a modal
 *
 * Every other thing done to a file in this application is a dialog over the
 * listing, because every other thing is one decision — a name, a destination, a
 * confirmation. Editing a document is not a decision; it is work, measured in
 * minutes, and it needs the window. A modal also cannot be linked to, reloaded
 * or left open in a second tab, and a draft that survives a closed tab is
 * pointless if the tab was the only way back to it.
 *
 * ## The three endpoints, and what each promises
 *
 * - `show` opens the editor. It is refused here if it would be refused at the
 *   save, because an editor that accepts an afternoon's typing and then will
 *   not keep it is worse than a door that does not open.
 * - `draft` is the autosave. JSON, not an Inertia visit: it fires every few
 *   seconds and must not re-render a page, re-run its props or touch the
 *   browser's history. It writes a row nobody else can see and no trail
 *   records.
 * - `commit` is **Save this version**. It goes through
 *   `DocumentEditor::commit()` into `FileManager::replace()` — the same door as
 *   the Replace dialog — so the result is an ordinary version N+1 and nothing
 *   about versioning is restated here.
 *
 * All three are gated on `files.edit`, which is the grant that already names
 * altering an item that exists, and then on the per-item rule in
 * `FileManager::mayReplace()`. No new permission: a module permission for
 * "editing" beside one for "replacing" would be two names for one capability,
 * which is how a role ends up holding half of it.
 */
class DocumentEditorController extends Controller
{
    public function __construct(
        private readonly DocumentEditor $editor,
        private readonly DocumentRegistrar $registrar,
        // The one evaluator. A formula answers where it will be written, by
        // the library that will write it; see `calculate()` below.
        private readonly SpreadsheetConverter $sheets,
        // For the one question this controller asks that is not the editor's:
        // may this person *read* the file, which is what makes a plain-words
        // refusal safe to show instead of a 404.
        private readonly AccessResolver $access,
        // Serving a picture is the same streaming path every other byte in
        // this application takes; `FileEditorImage` implements `StoredBytes`
        // so that this is one call and not a ninth place a file handle opens.
        private readonly FileStorage $storage,
    ) {}

    /**
     * Open the editor on a file's current version.
     *
     * Only ever the current version, and that is the same rule a replacement
     * answers to: a new version is written on top of the one that is current,
     * so editing a superseded one and saving would silently discard whatever
     * replaced it. Bringing an old version back is `revertTo()`'s job, from the
     * version history, where the act is named for what it is.
     */
    public function show(Request $request, string $file): Response
    {
        $model = $this->locate($file);
        $actor = $request->user();

        $refusal = $this->editor->refusalFor($actor, $model);

        /*
         * A refusal to edit is a 404, matching every other refusal on a file
         * URL in this application: "you may not edit this" and "there is no
         * such file" must be indistinguishable, or the difference between them
         * confirms that an identifier exists.
         *
         * The one exception is somebody who may *read* the file and not replace
         * it — they already know it exists, so they are told why in plain
         * words rather than shown a 404 over a file sitting in front of them.
         */
        abort_if($refusal !== null && ! $this->mayAtLeastRead($request, $model), 404, $refusal);

        $format = EditorFormat::forExtension($model->extensionName());
        $draft = $actor !== null ? $this->editor->draftFor($actor, $model) : null;

        /*
         * **A document that cannot be read is a refusal, not a 500.**
         *
         * Both converters throw a sentence rather than a stack — a workbook
         * with more rows than the editor can hold whole, a `.docx` whose
         * parts will not parse — and each of those is something the person
         * can act on: download it, edit it where it was written, save the
         * result as a version. Rendering a crash page instead tells them the
         * application is broken when the file is simply larger or older than
         * this editor promises to handle. The refusal is taken *before* the
         * props are built, so nothing downstream has to cope with a body
         * that was never read.
         */
        $body = '';

        if ($refusal === null) {
            try {
                $body = $this->contents($model, $format, $actor);
            } catch (RuntimeException $e) {
                $refusal = $e->getMessage();
            }
        }

        /*
         * The hold, taken when the editor opens and only where it could
         * produce unsaved work.
         *
         * Keyed on the session rather than on the draft row, so the lock
         * belongs to *this* browser's open edit and a draft from another day
         * or another device holds nothing. `HoldTheOpenEditor` releases it
         * by itself the moment the draft is gone, which is what makes a
         * commit, a discard, and anything else that clears the row all end
         * it without having to remember to.
         */
        if ($refusal === null) {
            $request->session()->put(HoldTheOpenEditor::KEY, $model->id);
        }

        return Inertia::render('files/editor', [
            'file' => [
                'public_id' => $model->public_id,
                'owner' => $model->owner?->public_id,
                'name' => $model->downloadName(),
                'extension' => $model->extensionName(),
                'size' => $model->sizeBytes(),
                'version' => $model->versionNumber(),
                'has_history' => $model->hasHistory(),
                /*
                 * The tracking code, when the file is a deliberately filed
                 * document's. The editor says it, because saving a version of
                 * a document whose code is printed on a folder is a different
                 * act from saving a version of a working file, and the person
                 * should know which one they are doing.
                 */
                'tracked' => $model->governingDocument() === null ? null : [
                    'code' => $model->governingDocument()->code,
                    'title' => $model->governingDocument()->title,
                    'url' => route('documents.show', $model->governingDocument()),
                ],
            ],
            'format' => $format?->value,
            'format_label' => $format?->label(),
            // Whether a save keeps the document byte for byte or re-writes it.
            // The page states this before the first keystroke, never after.
            'is_exact' => $format?->isExact() ?? false,
            /*
             * Empty whenever the editor will not open, and that is not
             * squeamishness: three of the four refusals are *about* the
             * contents — a format this cannot read, a file too large to hold
             * whole, a stamp drawn into the bytes — so reading them anyway
             * would do the expensive thing the refusal exists to avoid. A
             * reader who may look at the document already has the preview,
             * which is the screen for reading it.
             */
            'body' => $body,
            /*
             * Which way up the paper is. The draft's answer wins where there
             * is one: turning the page is an edit like any other, and an
             * autosave that kept the text and dropped the orientation would
             * reopen somebody's landscape document as portrait.
             */
            'orientation' => $refusal !== null || $format !== EditorFormat::Html
                ? 'portrait'
                : ($draft?->orientation ?? $this->editor->orientationOf($model, $format)),
            'orientations' => WordDocumentConverter::ORIENTATIONS,
            /*
             * Which sheet, on the same terms — and the sizes it is drawn at,
             * so the canvas measures a page from the same numbers the writer
             * puts in the file rather than from a second copy of them.
             */
            'paper' => $refusal !== null || $format !== EditorFormat::Html
                ? 'letter'
                : ($draft?->paper ?? $this->editor->paperOf($model, $format)),
            'papers' => WordDocumentConverter::choices(),
            'draft' => $draft === null ? null : [
                'body' => $draft->body,
                'base_version' => $draft->base_version,
                'saved_at' => $draft->saved_at,
                /*
                 * The file moved on while this draft sat here. Stated, never
                 * resolved: whether the typing or the replacement is the one
                 * to keep is not a question a program can answer, and guessing
                 * loses somebody's work either way.
                 */
                'is_stale' => $draft->isStale($model),
            ],
            'can' => [
                // `false` leaves the editor read-only rather than closing it,
                // so somebody who may read the document still gets to read it
                // in the editor they followed a link to.
                'save' => $refusal === null,
            ],
            'refusal' => $refusal,
            'limits' => ['max_body' => DocumentEditor::MAX_BODY],
            /*
             * The typography the toolbar may offer, sent from the one place it
             * is decided.
             *
             * `EditorHtml` is the statement of which faces and sizes this
             * subset carries, and a dropdown built from a second copy of that
             * list is a dropdown that offers a face the sanitiser drops — a
             * choice somebody makes, autosaves, and finds gone. Which is the
             * same reason the upload settings screen is built from the file
             * catalogue rather than from a list of its own.
             */
            'typography' => [
                'families' => EditorHtml::FONT_FAMILIES,
                'sizes' => EditorHtml::FONT_SIZES,
            ],
            /*
             * The grid's own vocabulary, sent for the same reason and with
             * the same rule: a toolbar built from a second copy of these
             * lists is a toolbar offering a format the gate drops.
             */
            'grid' => [
                'families' => EditorGrid::FONT_FAMILIES,
                'sizes' => EditorGrid::FONT_SIZES,
                'formats' => array_keys(EditorGrid::NUMBER_FORMATS),
                'max_rows' => EditorGrid::MAX_ROWS,
                'max_columns' => EditorGrid::MAX_COLUMNS,
                'max_sheets' => EditorGrid::MAX_SHEETS,
                'default_width' => EditorGrid::DEFAULT_WIDTH,
                'default_height' => EditorGrid::DEFAULT_HEIGHT,
                'min_width' => EditorGrid::MIN_WIDTH,
                'max_width' => EditorGrid::MAX_WIDTH,
            ],
            'return_url' => $this->returnUrl($model),
            /*
             * Whether the reader arrived here because the hold sent them
             * back, and where they were going — so the page can open the
             * dialog on the right answer rather than leaving them on an
             * editor they did not ask for with no explanation.
             */
            'held' => $request->boolean('unsaved'),
            'held_from' => $this->safeReturn($request->session()->pull(HoldTheOpenEditor::INTENT)),
        ]);
    }

    /**
     * Autosave. JSON in, JSON out, and no page re-render.
     *
     * `base_version` is deliberately not accepted from the client. It is
     * recorded once, when the draft row is created, from the file as the server
     * sees it — a client that could set it could silently clear its own
     * staleness warning.
     */
    public function draft(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'public_id' => ['required', 'string', 'size:26'],
            'format' => ['required', 'string', 'in:html,sheet,text'],
            // Nullable rather than required: emptying a document is a real
            // edit, and an autosave that refused a cleared page would be the
            // one keystroke that does not get kept.
            'body' => ['nullable', 'string', 'max:'.DocumentEditor::MAX_BODY],
            'orientation' => ['nullable', 'string', Rule::in(WordDocumentConverter::ORIENTATIONS)],
            'paper' => ['nullable', 'string', Rule::in(array_keys(WordDocumentConverter::PAPERS))],
        ]);

        $file = $this->locate($validated['public_id']);

        $draft = $this->editor->saveDraft(
            $request->user(),
            $file,
            EditorFormat::from($validated['format']),
            $validated['body'] ?? '',
            $validated['orientation'] ?? null,
            $validated['paper'] ?? null,
        );

        return response()->json([
            'saved_at' => $draft->saved_at,
            'base_version' => $draft->base_version,
            'current_version' => $file->versionNumber(),
            /*
             * **The formulas, answered, on the way back from the autosave.**
             *
             * A spreadsheet whose formulas do not answer is a table, and the
             * obvious way to make them answer quickly is to evaluate them in
             * the browser — which is a second implementation of Excel's
             * function library, disagreeing with the one that writes the file
             * the moment either is extended, and disagreeing *silently*,
             * because a number looks like a number. So the grid is evaluated
             * by the library that will write it, and the answers ride back on
             * a request the page was making anyway: no second endpoint, no
             * second evaluator, and nothing on screen the saved file will not
             * also say.
             *
             * It answers from the **cleaned** draft rather than the request,
             * so what is calculated is exactly what was stored.
             */
            'values' => $draft->format === EditorFormat::Sheet
                ? $this->sheets->calculate($draft->body)
                : null,
        ]);
    }

    /**
     * Let go of the hold, keeping the draft.
     *
     * The third answer the dialog offers, and the one that makes the lock a
     * question rather than a trap: somebody may decide the draft can wait,
     * and nothing about keeping it for later should cost them the rest of
     * the application. The draft row is untouched — reopening the editor
     * takes the hold again, which is the honest behaviour, because at that
     * point there is once more an open edit in this browser.
     */
    public function release(Request $request): JsonResponse
    {
        $request->session()->forget(HoldTheOpenEditor::KEY);
        $request->session()->forget(HoldTheOpenEditor::INTENT);

        return response()->json(['released' => true]);
    }

    /** Throw the draft away. The file was never touched, so nothing is undone. */
    public function discard(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'public_id' => ['required', 'string', 'size:26'],
        ]);

        $file = $this->locate($validated['public_id']);

        $this->editor->discardDraft($request->user(), $file);

        return response()->json(['discarded' => true]);
    }

    /**
     * Save this version: the edit ends and the file's bytes are superseded.
     *
     * The draft is deleted **after** the replacement commits, never before. A
     * failed commit must leave the work exactly where it was — the one outcome
     * an editor may not produce is a refusal that also loses the text.
     */
    public function commit(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'public_id' => ['required', 'string', 'size:26'],
            'format' => ['required', 'string', 'in:html,sheet,text'],
            'body' => ['nullable', 'string', 'max:'.DocumentEditor::MAX_BODY],
            'note' => ['nullable', 'string', 'max:255'],
            'orientation' => ['nullable', 'string', Rule::in(WordDocumentConverter::ORIENTATIONS)],
            'paper' => ['nullable', 'string', Rule::in(array_keys(WordDocumentConverter::PAPERS))],
            'return_to' => ['nullable', 'string', 'max:2048'],
        ]);

        $file = $this->locate($validated['public_id']);
        $actor = $request->user();

        // Read before the replacement, because `replace()` resets the column
        // and the question is about the version being superseded.
        $wasStamped = $file->stamp?->carriesTheCode() ?? false;

        $updated = $this->editor->commit(
            $actor,
            $file,
            EditorFormat::from($validated['format']),
            $validated['body'] ?? '',
            $validated['note'] ?? null,
            $request,
            $validated['orientation'] ?? null,
            $validated['paper'] ?? null,
        );

        $this->editor->discardDraft($actor, $updated);

        /*
         * The new version carries the same tracking code, so it needs the same
         * mark — and the row must stop claiming the one drawn into the bytes
         * this just superseded. Exactly what `FileActionController::replace()`
         * does after its own replacement, because it is the same act.
         *
         * **This is the other half of the strip.** The editor lifted our cover
         * page out before showing the document, so the bytes it just wrote
         * carry no mark at all; drawing a fresh one here is what keeps a
         * printed tracking code pointing at a document that still states it.
         * `$wanted` follows what the superseded version actually carried, so
         * an unstamped document stays unstamped: an edit is not the moment to
         * start marking a file nobody asked to have marked.
         */
        if ($updated->document) {
            $this->registrar->restampAfterReplacement($updated->document, $updated, $wasStamped);
        }

        /*
         * The save ends the edit, so it lands where the reader came from.
         *
         * It used to re-render the editor, which is the tidy answer and the
         * wrong one: somebody who has just said "this is the version" is done
         * with the document, and leaving them on the writing surface invites a
         * second edit of bytes they have already published. Where the page
         * sends nothing usable — a bookmark, a reload, a hand-made request —
         * the server's own guess answers, exactly as Back does.
         */
        return redirect($this->safeReturn($validated['return_to'] ?? null) ?? $this->returnUrl($updated))
            ->with('success', "Saved as version {$updated->versionNumber()}.");
    }

    /**
     * Serve a picture the document holds.
     *
     * **Resolved against the file, never against the image.** Whoever may read
     * a document may see the pictures in it, which is the same rule a
     * superseded version answers to — so `AccessResolver` has not heard of
     * `FileEditorImage` and must not. A second subject would be a second,
     * quieter door to one document's contents, which is precisely what
     * `forFile()` delegating to `forDocument()` exists to prevent.
     *
     * `view` and not `download`, because this *is* the viewing: the bytes are
     * streamed by this application to a reader it has already admitted, no URL
     * is minted, and nothing leaves the building — the distinction `download`
     * marks is a copy leaving the server, and a picture drawn inside a
     * document is not one.
     *
     * A 404 rather than a 403 for a picture that is not this reader's to see,
     * matching every other obfuscated-id route here: "not yours" and "no such
     * image" must stay indistinguishable.
     */
    public function image(Request $request, FileEditorImage $image): mixed
    {
        $file = $image->file;

        if (! $file instanceof File || ! $this->access->allows($request->user(), $file, FileAbility::View)) {
            abort(404);
        }

        return $this->storage->inline($image);
    }

    /**
     * Take a picture into the document being edited.
     *
     * Three gates, and each is somebody else's rule rather than this
     * endpoint's. **`mayEdit()`**, because placing a picture in a document is
     * editing it — there is no narrower question to ask, and a reader who may
     * not save cannot usefully insert. **`UploadPolicy`**, because this is a
     * byte arriving from a browser, which is the one gate every other byte in
     * this application passes; an administrator who has not permitted `.png`
     * has said something about this upload too. And
     * `WordDocumentConverter::IMAGE_EXTENSIONS`, which is the set a commit can
     * actually write — PHPWord embeds JPEG, GIF and PNG and nothing else, so
     * admitting a WebP here would mean an upload that works, a draft that
     * shows the picture and a commit that refuses the whole document. A
     * refusal now is a sentence; a refusal then is an afternoon's work that
     * will not save.
     *
     * The response is the URL and nothing else: the editor inserts it, and the
     * markup is already in the column's vocabulary by the time the next
     * autosave runs.
     */
    public function uploadImage(Request $request, UploadPolicy $policy): JsonResponse
    {
        $validated = $request->validate([
            'public_id' => ['required', 'string', 'size:26'],
            'image' => $policy->singleRules(),
        ]);

        $file = $this->locate($validated['public_id']);
        $actor = $request->user();

        if (! $this->editor->mayEdit($actor, $file)) {
            abort(404);
        }

        $upload = $request->file('image');

        $policy->assertPermitted($upload, 'image');

        $extension = FileTypes::normalize($upload->getClientOriginalExtension());

        if (! in_array($extension, WordDocumentConverter::IMAGE_EXTENSIONS, true)) {
            throw ValidationException::withMessages([
                'image' => 'A document can hold a PNG, a JPEG or a GIF. Save this picture as one of those and try again.',
            ]);
        }

        $image = $this->editor->storeImage(
            $file,
            $actor,
            (string) file_get_contents($upload->getRealPath()),
            FileTypes::canonicalMimeType($extension) ?? (string) $upload->getMimeType(),
            $extension,
        );

        return response()->json(['url' => $this->editor->imageUrl($image)]);
    }

    /**
     * A return target the page asked for, or null.
     *
     * **A path on this site and nothing else.** A redirect target taken from
     * the request is an open redirect unless the server narrows it, and an
     * open redirect on an authenticated application is a way to land somebody
     * who has just signed in on a page somebody else chose. One leading slash
     * and no second one, which rules out `//evil.example` — a protocol-relative
     * URL that reads as a path and is not one — and anything with a scheme.
     *
     * Deliberately not `URL::isValidUrl()` or a host comparison: the only
     * thing this ever needs to accept is a path this application generated,
     * and the narrowest rule that accepts those is the one least likely to be
     * widened by accident later.
     */
    private function safeReturn(?string $target): ?string
    {
        $target = trim((string) $target);

        if (preg_match('#^/(?!/)[^\\\\]*$#', $target) !== 1) {
            return null;
        }

        /*
         * One parameter is dropped, and it is not a safety rule but a
         * correctness one.
         *
         * The document page and the preview both take `?version=N`, and the
         * page's note of where it came from is written **before** the edit —
         * so somebody who opened the editor from version 1 was redirected to
         * version 1 after saving version 2. The page then showed the bytes
         * they had just replaced and called them current, which reads as a
         * save that silently did nothing, and was reported as exactly that.
         * Stripped here as well as in `editorReturn.js` because this is the
         * side that issues the redirect, and a rule only the page keeps is
         * not a rule.
         */
        [$path, $query] = array_pad(explode('?', $target, 2), 2, null);

        if ($query === null || $query === '') {
            return $path;
        }

        parse_str($query, $parameters);
        unset($parameters['version']);

        return $parameters === [] ? $path : $path.'?'.http_build_query($parameters);
    }

    /**
     * Where Back goes: the document's own page when the file is a filed
     * document's, and the folder it sits in otherwise.
     *
     * Computed on the server because the editor may be opened from a link, a
     * second tab or a reload, none of which has a history to go back through.
     */
    private function returnUrl(File $file): string
    {
        $document = $file->governingDocument();

        if ($document !== null) {
            return route('documents.show', $document);
        }

        return route('files.index', $file->folder?->is_root ? [] : ['folder' => $file->folder?->public_id]);
    }

    private function contents(File $file, ?EditorFormat $format, ?User $viewer): string
    {
        return $format === null ? '' : $this->editor->read($file, $format, $viewer);
    }

    /**
     * Does this person at least hold the read that makes an explanation safe?
     *
     * Only `view`, and through the resolver like everything else — so the
     * editor's plain-words refusal is shown to somebody already looking at the
     * document, and a stranger still gets the 404.
     */
    private function mayAtLeastRead(Request $request, File $file): bool
    {
        return $this->access->allows($request->user(), $file, FileAbility::View);
    }

    /**
     * The file, by its public identifier, or a 404.
     *
     * No owner segment, unlike the byte routes: this is a page behind `auth`
     * and `files.edit` rather than a URL that serves bytes, and the per-item
     * rule is `mayReplace()` either way. A wrong identifier is a 404.
     */
    private function locate(string $publicId): File
    {
        return File::query()
            ->with(['folder', 'document', 'owner:id,public_id'])
            ->where('public_id', $publicId)
            ->firstOrFail();
    }
}
