<?php

namespace App\Services\Files;

use App\Contracts\StoredBytes;
use App\Enums\DocumentStamp;
use App\Enums\EditorFormat;
use App\Models\File;
use App\Models\FileEditDraft;
use App\Models\FileEditorImage;
use App\Models\User;
use App\Services\Documents\ExcelCoverSheet;
use App\Services\Documents\SpreadsheetConverter;
use App\Services\Documents\WordCoverPage;
use App\Services\Documents\WordDocumentConverter;
use App\Services\TrackingCodeService;
use App\Support\EditorGrid;
use App\Support\EditorHtml;
use App\Support\FileTypes;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Editing a document's contents in the browser, and what the two buttons mean.
 *
 * ## Two promises, deliberately not one
 *
 * **Autosave** keeps what somebody has typed, in a row of their own, and
 * changes nothing about the file: no new version, no bytes written, no audit
 * row, nothing any other reader can see. **Save this version** ends the edit
 * and goes through `FileManager::replace()` — the same door the Replace dialog
 * and the document edit form use — so the result is an ordinary version N+1
 * with the lock, the transaction, the activity row, the `FileReplaced` entry on
 * the document's trail and the re-stamp all taken from the one place that owns
 * them.
 *
 * Nothing here is a second way to write a file. That is the whole of the
 * design: the editor produces *bytes*, and bytes go where every other upload's
 * bytes go.
 *
 * ## Who may edit is who may replace
 *
 * `FileManager::mayReplace()` and nothing beside it — the `rename` ability on
 * the item, plus the rule that only a tracked document's own uploader may swap
 * the bytes a printed tracking code names. A second question here ("may this
 * person edit?") would be a second statement of one rule, which is what
 * `AccessResolver` exists to end, and the drift would be a document somebody
 * can type into and then cannot save.
 *
 * The editor is therefore refused *before it opens* rather than at the commit.
 * An editor that accepts an afternoon's typing and then refuses to keep it is
 * worse than a door that does not open.
 *
 * ## What the editor cannot promise
 *
 * A plain-text file round trips exactly: the editor holds the file's own
 * characters. A `.docx` does not, and `WordDocumentConverter` says why at
 * length — the saved version is a clean re-write of the subset this editor can
 * hold, not the original with edits applied. `format` carries which of the two
 * a document is, and `EditorFormat::isExact()` is what the page says it with,
 * before the first keystroke rather than after the save.
 */
class DocumentEditor
{
    /**
     * The ceiling, and it is about saving rather than about rendering.
     *
     * `OfficeRenderer` gates a *preview* above a size because the cost falls on
     * the reader's machine. This gate exists for a different and harder reason:
     * the editor holds the whole document and a commit writes the whole
     * document back, so a file the editor could only partly load would be
     * **truncated** by its own save. `FilePreview`'s text mode is allowed to
     * read to a ceiling and stop — a reader wants the top of a log — and that
     * is exactly what an editor may not do.
     *
     * Eight megabytes of a word-processed document is a long report. A file
     * above it opens read-only, saying so.
     */
    public const MAX_BYTES = 8 * 1024 * 1024;

    /** What one autosave may carry, in characters of body. */
    public const MAX_BODY = 4_000_000;

    /**
     * The mark `externalise()` puts on a picture it could not resolve, so the
     * `<img>` around it can be removed in a second pass. A token rather than a
     * real URL, because anything that looks like one is something PHPWord
     * would try to fetch.
     */
    private const UNRESOLVED_IMAGE = 'doctrack:unresolved-image';

    public function __construct(
        private readonly FileStorage $storage,
        private readonly FilePathFactory $paths,
        private readonly FileManager $files,
        private readonly WordDocumentConverter $word,
        private readonly SpreadsheetConverter $sheets,
        /*
         * The cover page, because the editor has to take this application's
         * own mark *out* of a document before showing it and let the registrar
         * draw a fresh one back in afterwards. One class knows what that block
         * looks like — the one that writes it.
         */
        private readonly WordCoverPage $cover,
    ) {}

    /**
     * Which editor these bytes open in, or null.
     *
     * Asked of the **bytes**, not the file, for the reason every other format
     * question in this application is: a version may be a different format
     * from the file's current one. The size is asked here too, because "too
     * large to edit" and "not an editable format" are answered by the same
     * caller and read the same way on screen.
     */
    public function formatFor(StoredBytes $bytes): ?EditorFormat
    {
        if ($bytes->sizeBytes() > self::MAX_BYTES) {
            return null;
        }

        return EditorFormat::forExtension($bytes->extensionName());
    }

    /**
     * May this person open the editor on this file?
     *
     * Three questions in the one order they can safely be asked: is there
     * somebody, may they replace these bytes, and is this a format the editor
     * can hold without losing what it cannot represent.
     */
    public function mayEdit(?User $actor, File $file): bool
    {
        return $actor !== null
            /*
             * The module permission as well as the record one, because this
             * is the single place both doors ask the question — the file
             * row's `editor_url` and the preview descriptor's — and the
             * editor's own routes carry `files.edit`. Without it a role that
             * may read storage and not alter it was offered "Edit contents"
             * on every document it owned, and the door refused.
             *
             * Here rather than at each caller for the reason `mayReplace()`
             * is asked here: two answers to "may this person edit this" is
             * how one of them comes to offer what the other refuses.
             */
            && $actor->can('files.edit')
            && $this->formatFor($file) !== null
            /*
             * A drawn mark the editor cannot lift out is the one format
             * question asked of the `File` rather than of the bytes, because a
             * stamp is a property of a filed document's current bytes and the
             * editor only ever opens those. `refusalFor()` says why at length.
             */
            && ! $this->stampIsInTheWay($file)
            && $this->files->mayReplace($actor, $file);
    }

    /**
     * Why not, in one sentence, for a file the editor will not open.
     *
     * The page says this instead of a disabled button with no explanation.
     * Null when it would open.
     */
    public function refusalFor(?User $actor, File $file): ?string
    {
        if ($actor === null) {
            return 'Sign in to edit this document.';
        }

        if ($file->sizeBytes() > self::MAX_BYTES) {
            return 'This document is too large to edit here. Download it, edit it in Word, and save the result as a new version.';
        }

        if (EditorFormat::forExtension($file->extensionName()) === null) {
            return 'This format cannot be edited here. Word documents (.docx), workbooks (.xlsx), plain text and Markdown can.';
        }

        /*
         * **A drawn mark is lifted out before editing and drawn again after
         * saving — and where it cannot be lifted out, the editor refuses.**
         *
         * A stamp is written *into* the document: for a `.docx`, a cover page
         * holding the code, the title and the symbol. It is this
         * application's mark rather than the author's content, so showing it
         * as editable text is wrong twice over — the symbol is an image this
         * editor cannot hold, and the code becomes five paragraphs anybody
         * can retype. `WordCoverPage::remove()` takes out exactly the block
         * `add()` wrote and refuses anything it does not recognise, and
         * `DocumentRegistrar::restampAfterReplacement()` draws a fresh one
         * into the saved version, which is what it already does after a
         * replacement from any other door.
         *
         * The refusal that remains is the honest residue: a document stamped
         * by some earlier shape of that code, or by something else, whose
         * mark this cannot lift. Editing it would flatten a printed tracking
         * code into prose, so it is refused and the alternative is named.
         */
        if ($this->stampIsInTheWay($file)) {
            return 'This document carries a tracking mark this editor cannot lift out and redraw, so editing here would lose it. Download it, edit it, and save the result as a new version.';
        }

        if (! $this->files->mayReplace($actor, $file)) {
            return $file->governingDocument() !== null
                ? 'Only the person who uploaded that document can edit its contents.'
                : 'You cannot edit that file.';
        }

        return null;
    }

    /**
     * The current contents of a file, as the editor holds them.
     *
     * The bytes are copied to a scratch path first, because PHPWord needs a
     * real local file and the managed disk is not required to be local. The
     * copy is removed in the `finally` whatever happens — a conversion that
     * throws must not leave a copy of somebody's document in `tmp/`.
     *
     * @throws RuntimeException when the stored bytes cannot be read as this format
     */
    public function read(File $file, EditorFormat $format, ?User $actor = null): string
    {
        if (! $this->storage->exists($file)) {
            throw new RuntimeException('The stored file is missing.');
        }

        $contents = (string) $this->storage->disk()->get($file->storage_path);

        if ($format === EditorFormat::Text) {
            /*
             * Returned as the file's own characters, with no conversion at
             * all. The editor shows it in a plain-text control, so there is
             * nothing to sanitise: the markup-shaped defence belongs to the
             * HTML format, and applying it here would corrupt a document whose
             * angle brackets are its content — a config file, a template, a
             * snippet of code.
             */
            return $contents;
        }

        if ($format === EditorFormat::Sheet) {
            return $this->readWorkbook($file, $contents);
        }

        $scratch = $this->scratch($file->extensionName());

        try {
            // Our own cover page comes out first, so the editor shows the
            // document and not the mark drawn on top of it. Null means there
            // was none, which is the ordinary case.
            file_put_contents($scratch, $this->withoutStamp($file, $contents) ?? $contents);

            /*
             * The converter's pictures become stored images before the markup
             * goes anywhere, which is the one place that conversion can
             * happen: `toHtml()` speaks `data:` URIs because it knows nothing
             * about this application, and the column must hold a link and
             * never a payload. A data URI therefore exists for the length of
             * this one call.
             *
             * Before the sanitiser, deliberately — it refuses a `data:` src,
             * so running it first would drop every picture in the document on
             * the way to storing them.
             */
            $html = $this->internalise($file, $actor, $this->word->toHtml($scratch));

            // Sanitised on the way out as well as on the way in. These are our
            // own converter's bytes rather than a browser's, so it is a
            // belt-and-braces pass — but the column and the editor should hold
            // one vocabulary, and this is where a document first enters it.
            return EditorHtml::sanitize($html);
        } finally {
            @unlink($scratch);
        }
    }

    /**
     * A workbook as the editor holds it: a grid, and our own sheet taken out.
     *
     * The cover sheet is lifted out here rather than in the converter, for
     * the reason the converter's pictures are turned into stored images here
     * — `SpreadsheetConverter` knows nothing about this application, which is
     * what lets it be tested against a `.xlsx` and an array with no database
     * at all. What the mark is called is `ExcelCoverSheet`'s business, and
     * whether this file carries one is the `File`'s.
     *
     * The removal is **exact rather than by name**: the row has to say the
     * workbook was stamped, the sheet has to be the first one, it has to
     * carry the cover's name, and the document's tracking code has to appear
     * in it. Without that last condition this would be "delete the first
     * sheet if it is called Tracking", which on somebody's own tracking sheet
     * deletes their work — silently, and with no way back.
     */
    private function readWorkbook(File $file, string $contents): string
    {
        $scratch = $this->scratch($file->extensionName());

        try {
            file_put_contents($scratch, $contents);

            $grid = $this->sheets->toGrid($scratch);

            return (string) json_encode($this->withoutCoverSheet($grid), JSON_UNESCAPED_UNICODE);
        } finally {
            @unlink($scratch);
        }
    }

    /**
     * The grid without this application's cover sheet, where it is there.
     *
     * @param  array{sheets: list<array<string, mixed>>, active: int}  $grid
     * @return array{sheets: list<array<string, mixed>>, active: int}
     */
    private function withoutCoverSheet(array $grid): array
    {
        if ($grid['sheets'] === []) {
            return $grid;
        }

        $first = $grid['sheets'][0];

        if ($first['name'] !== ExcelCoverSheet::SHEET_NAME) {
            return $grid;
        }

        /*
         * **A tracking code, not this document's** — and that is the same
         * correction the Word strip just made, for the same case.
         *
         * A workbook can carry a cover sheet naming a *different* document:
         * replacing a tracked file with a copy of another tracked one brings
         * the sheet in with the bytes, and this row honestly says the
         * workbook was never stamped. Asked for this document's own code,
         * the test failed and the foreign cover was shown in the grid as an
         * ordinary sheet, to be edited and saved back.
         *
         * The guard that mattered is still here. `ExcelCoverSheet` names its
         * sheet `Tracking`, which somebody's own sheet may well be called
         * too — so what makes this exact rather than a guess is the second
         * condition, that a cell holds a string shaped like a code this
         * application issues. A sheet called Tracking with no such cell is
         * left where it is, in front of the person.
         */
        $carriesACode = false;

        foreach ($first['cells'] as $cell) {
            if (TrackingCodeService::looksLikeCode((string) ($cell['v'] ?? ''))) {
                $carriesACode = true;

                break;
            }
        }

        if (! $carriesACode) {
            return $grid;
        }

        $sheets = array_values(array_slice($grid['sheets'], 1));

        return $sheets === [] ? $grid : ['sheets' => $sheets, 'active' => 0];
    }

    /** This person's draft on this file, or null. */
    public function draftFor(User $actor, File $file): ?FileEditDraft
    {
        return FileEditDraft::query()
            ->where('file_id', $file->id)
            ->where('user_id', $actor->id)
            ->first();
    }

    /**
     * Keep what has been typed, without ending the edit.
     *
     * Written to one row per person per file, so a second autosave replaces the
     * first rather than accumulating — a draft is the current state of an edit,
     * not a history of one. `base_version` is **not** refreshed on a later
     * save: it records which bytes this editing session started from, which is
     * what makes a replacement arriving underneath it visible rather than
     * silently adopted.
     */
    public function saveDraft(
        User $actor,
        File $file,
        EditorFormat $format,
        string $body,
        ?string $orientation = null,
        ?string $paper = null,
    ): FileEditDraft {
        $this->assertEditable($actor, $file);

        $body = $this->clean($format, $body);
        $orientation = self::orientation($orientation);
        $paper = WordDocumentConverter::paper($paper);

        $draft = $this->draftFor($actor, $file);

        if ($draft === null) {
            return FileEditDraft::create([
                'file_id' => $file->id,
                'user_id' => $actor->id,
                'base_version' => $file->versionNumber(),
                'format' => $format,
                'orientation' => $orientation,
                'paper' => $paper,
                'body' => $body,
                'saved_at' => now(),
            ]);
        }

        $draft->update([
            'format' => $format,
            'orientation' => $orientation,
            'paper' => $paper,
            'body' => $body,
            'saved_at' => now(),
        ]);

        return $draft;
    }

    /** Portrait for anything this does not recognise, including null. */
    public static function orientation(?string $value): string
    {
        return in_array($value, WordDocumentConverter::ORIENTATIONS, true) ? $value : 'portrait';
    }

    /**
     * Which way up the paper is in the stored document.
     *
     * Only a Word document has an answer; a text file and a workbook have no
     * page at all, and the editor draws neither on paper.
     */
    public function orientationOf(File $file, EditorFormat $format): string
    {
        if ($format !== EditorFormat::Html || ! $this->storage->exists($file)) {
            return 'portrait';
        }

        $scratch = $this->scratch($file->extensionName());

        try {
            file_put_contents($scratch, (string) $this->storage->disk()->get($file->storage_path));

            return $this->word->orientationOf($scratch);
        } catch (Throwable) {
            return 'portrait';
        } finally {
            @unlink($scratch);
        }
    }

    /**
     * Which sheet the stored document is written on.
     *
     * Only a Word document has an answer, for the reason the orientation
     * above has none for the others: a text file and a workbook are not drawn
     * on paper here at all.
     */
    public function paperOf(File $file, EditorFormat $format): string
    {
        if ($format !== EditorFormat::Html || ! $this->storage->exists($file)) {
            return 'letter';
        }

        $scratch = $this->scratch($file->extensionName());

        try {
            file_put_contents($scratch, (string) $this->storage->disk()->get($file->storage_path));

            return $this->word->paperOf($scratch);
        } catch (Throwable) {
            return 'letter';
        } finally {
            @unlink($scratch);
        }
    }

    /** Throw the draft away. The file is untouched, because it always was. */
    public function discardDraft(User $actor, File $file): void
    {
        $this->draftFor($actor, $file)?->delete();
    }

    /**
     * End the edit: these contents become the file's next version.
     *
     * The body is composed into real bytes, wrapped as an upload and handed to
     * `FileManager::replace()`. Everything a replacement means then happens
     * exactly once, in the place that owns it — the ability check, the row
     * lock, the transaction, the `file_versions` row, the activity row, the
     * failure row, the `FileReplaced` entry on a tracked document's trail and
     * the register's `file_name`.
     *
     * **No upload-policy check**, which follows the precedent `revertTo()`
     * set: these are an existing file's own bytes in its own format, they
     * satisfied the policy when they arrived, and re-checking would mean an
     * administrator narrowing the permitted types made existing documents
     * uneditable — a settings change deciding something about the past. The
     * size is bounded by `MAX_BODY` and by `EditorHtml` dropping images, so
     * there is no unbounded growth for the policy to be standing guard over.
     *
     * The scratch file is removed in the `finally`, after the replacement has
     * copied the bytes it needs onto the managed disk.
     */
    public function commit(
        User $actor,
        File $file,
        EditorFormat $format,
        string $body,
        ?string $note = null,
        ?Request $request = null,
        ?string $orientation = null,
        ?string $paper = null,
    ): File {
        $this->assertEditable($actor, $file);

        $body = $this->clean($format, $body);
        $scratch = $this->scratch($file->extensionName());

        try {
            $this->compose(
                $format,
                $this->externalise($file, $body),
                $scratch,
                self::orientation($orientation),
                WordDocumentConverter::paper($paper),
            );

            /*
             * `test: true` on the last argument, which is what lets an
             * `UploadedFile` be built around a path this application wrote
             * rather than one PHP received. It is the only honest way to reach
             * `replace()`: the alternative is a second entry point into
             * `FileVersionService` taking a path instead of an upload, which
             * would be a second answer to "how does a file get a new version".
             *
             * The name is the version it supersedes, unchanged. A version is
             * the same document by definition, and `files.name` is deliberately
             * never rewritten by a replacement.
             */
            $upload = new UploadedFile(
                $scratch,
                $file->downloadName(),
                $file->mime_type,
                null,
                true,
            );

            return $this->files->replace($actor, $file, $upload, $note, $request);
        } finally {
            @unlink($scratch);
        }
    }

    /**
     * Store a picture this document holds, and answer the row.
     *
     * **One door for both sources**, which is the point: a picture lifted out
     * of a `.docx` and a picture somebody uploads in the editor are the same
     * thing a moment later, so they are stored by one method and are
     * indistinguishable afterwards. The alternative — an upload path and an
     * extraction path — is two answers to "where do this document's pictures
     * live", and the first drift is a commit that can find one kind and not
     * the other.
     *
     * Content-addressed per file, so opening a document twice does not store
     * its letterhead twice: `unique(file_id, sha256)` is the rule and this is
     * the read that uses it. The row is returned either way, so the caller
     * cannot tell a first open from a fortieth — which is what makes `read()`
     * idempotent.
     */
    public function storeImage(File $file, ?User $actor, string $bytes, string $mime, string $extension): FileEditorImage
    {
        $sha = hash('sha256', $bytes);

        $existing = FileEditorImage::query()
            ->where('file_id', $file->id)
            ->where('sha256', $sha)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $image = new FileEditorImage([
            'file_id' => $file->id,
            'sha256' => $sha,
            'disk' => $file->disk,
            'mime_type' => $mime,
            'extension' => $extension,
            'size_bytes' => strlen($bytes),
            'created_by_id' => $actor?->id,
        ]);

        // The id first, because the path is derived from it — the same order
        // `FileStorage::store()` takes, and for the same reason: no part of a
        // path ever comes from anything a person typed or uploaded.
        $image->public_id = FileEditorImage::freshPublicId();
        $image->storage_path = $this->paths->editorImageFor($file, $image->public_id, $extension);

        $this->storage->disk()->put($image->storage_path, $bytes);

        $image->save();

        return $image;
    }

    /** Where the editor's markup points at a stored picture. */
    public function imageUrl(FileEditorImage $image): string
    {
        return '/files/editor/image/'.$image->public_id;
    }

    /**
     * Every `data:` picture in this markup, stored and replaced by its URL.
     *
     * This is the whole of how an image gets out of a `.docx` and into the
     * editor, and the reason it lives here rather than in the converter is
     * that it needs a `File` — which is exactly what the converter is kept
     * ignorant of.
     *
     * An entry whose base64 will not decode is left alone rather than guessed
     * at; the sanitiser then drops it, because the one thing worse than a
     * missing picture is a broken one with our own URL on it.
     */
    private function internalise(File $file, ?User $actor, string $html): string
    {
        if (! str_contains($html, 'data:image/')) {
            return $html;
        }

        return self::rewritten(preg_replace_callback(
            '#src="data:(image/[a-z0-9.+-]+);base64,([^"]+)"#i',
            function (array $match) use ($file, $actor): string {
                $bytes = base64_decode($match[2], true);

                if ($bytes === false || $bytes === '') {
                    return $match[0];
                }

                $image = $this->storeImage(
                    $file,
                    $actor,
                    $bytes,
                    strtolower($match[1]),
                    FileTypes::extensionForMimeType(strtolower($match[1])) ?? 'png',
                );

                return 'src="'.$this->imageUrl($image).'"';
            },
            $html,
        ));
    }

    /**
     * A rewrite of a document's markup, or nothing at all.
     *
     * PCRE reports a blown backtrack or recursion limit by **returning
     * null**, and every one of these rewrites runs over a document that may
     * carry a picture as a multi-megabyte `data:` URI — so null is a reachable
     * answer here rather than a theoretical one. Casting it, which is what
     * these call sites used to do, turns the person's document into an empty
     * string: on an autosave that empties the draft, and on a commit it
     * writes an empty version. Refusing costs one save and says why.
     *
     * @throws RuntimeException when the pattern could not be applied
     */
    private static function rewritten(?string $html): string
    {
        if ($html === null) {
            throw new RuntimeException(
                'This document is too large for the editor to handle: '.preg_last_error_msg().'.'
            );
        }

        return $html;
    }

    /**
     * Every stored picture in this markup, back as a `data:` URI.
     *
     * The other half of `internalise()`, and it exists for the same reason:
     * `WordDocumentConverter` writes a picture it can read the bytes of, and
     * handing it a URL would mean PHPWord fetching it over HTTP from inside a
     * commit — a request from the server to itself, carrying no session, for a
     * file the resolver would refuse. (PHPWord does exactly that with a `src`
     * it cannot find on disk; see `Html::parseImage()`.)
     *
     * **Only this file's own images**, looked up by `file_id` as well as by
     * `public_id`. The markup arrives from a request, so a `public_id` in it
     * is something a person could have typed: without the first clause, a URL
     * naming a picture from somebody else's document would be fetched and
     * written into this one.
     *
     * **An `<img>` that cannot be resolved is removed, not left alone**, and
     * that is not tidiness. PHPWord's HTML parser *throws* on a `src` it
     * cannot load — having first tried to fetch it over HTTP — so a single
     * unresolvable picture does not lose the picture, it refuses the entire
     * save. Dropping it writes the document the person has, minus a picture
     * that was never ours; leaving it in loses the afternoon.
     */
    private function externalise(File $file, string $html): string
    {
        if (! str_contains($html, '/files/editor/image/')) {
            return $html;
        }

        $html = self::rewritten(preg_replace_callback(
            '#src="/files/editor/image/([A-Za-z0-9]{26})"#',
            function (array $match) use ($file): string {
                $image = FileEditorImage::query()
                    ->where('file_id', $file->id)
                    ->where('public_id', $match[1])
                    ->first();

                $bytes = $image === null ? null : $this->storage->disk()->get($image->storage_path);

                if ($image === null || ! is_string($bytes) || $bytes === '') {
                    // Marked rather than removed here, because this callback
                    // sees one attribute and the element around it is what
                    // has to go.
                    return 'src="'.self::UNRESOLVED_IMAGE.'"';
                }

                return 'src="data:'.$image->mimeType().';base64,'.base64_encode($bytes).'"';
            },
            $html,
        ));

        /*
         * Only when there is something to remove. The pattern spans an
         * element's whole attribute list, and by this point a neighbouring
         * picture's `src` is megabytes of base64 — so running it over every
         * document, to match nothing in almost all of them, is the shape that
         * blows the backtrack limit. The marker is ours and cannot be typed:
         * `EditorHtml` admits one `src` and it is not this one.
         */
        if (! str_contains($html, self::UNRESOLVED_IMAGE)) {
            return $html;
        }

        return self::rewritten(preg_replace(
            '#<img\b[^>]*src="'.preg_quote(self::UNRESOLVED_IMAGE, '#').'"[^>]*>#i',
            '',
            $html,
        ));
    }

    /**
     * Turn a body into bytes of the file's own format.
     *
     * @throws ValidationException when the contents cannot be written as this format
     */
    private function compose(
        EditorFormat $format,
        string $body,
        string $destination,
        string $orientation = 'portrait',
        string $paper = 'letter',
    ): void {
        if ($format === EditorFormat::Text) {
            /*
             * Written with the line endings the editor sent, normalised to
             * `\n`. A browser's `textarea` submits CRLF, so a file edited once
             * would otherwise come back with every line ending doubled in
             * length and read as modified from top to bottom in any diff.
             */
            file_put_contents($destination, str_replace(["\r\n", "\r"], "\n", $body));

            return;
        }

        try {
            if ($format === EditorFormat::Sheet) {
                $this->sheets->toXlsx($body, $destination);

                return;
            }

            $this->word->toDocx($body, $destination, $orientation, $paper);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['body' => $e->getMessage()]);
        }
    }

    /**
     * Does a mark drawn into these bytes stop the editor opening?
     *
     * Only when it cannot be lifted out. A `.docx` cover page can be, so a
     * stamped Word document is editable; anything else carrying a drawn code
     * — an image, a PDF, a workbook, a deck — is not a format this editor
     * opens anyway, and a Word document whose mark this does not recognise is
     * the one real refusal.
     */
    private function stampIsInTheWay(File $file): bool
    {
        if (! ($file->stamp?->carriesTheCode() ?? false)) {
            return false;
        }

        if (! $this->storage->exists($file)) {
            return true;
        }

        /*
         * **A workbook's mark is never in the way**, and that is a different
         * answer from the Word one rather than a laxer version of it.
         *
         * A Word stamp is a block *inside* the document, so editing a
         * document whose block cannot be found would flatten a printed
         * tracking code into prose — the editor has to recognise it before it
         * can promise to put it back. A workbook's stamp is a sheet of its
         * own, the editor re-writes the whole workbook, and the registrar
         * draws a fresh sheet into the saved version; there is nothing to
         * lift out of the bytes and nothing to flatten.
         *
         * So this is not asked here, where it would mean parsing a workbook
         * on **every file row of every listing** — `mayEdit()` is what
         * decides whether a row offers an Edit — but at the read, where the
         * workbook is open anyway. `withoutCoverSheet()` is exact there, and
         * its honest residue is the safe one: a cover sheet it does not
         * recognise stays in the grid as an ordinary sheet, in front of the
         * person, rather than being silently deleted.
         */
        if ($file->stamp === DocumentStamp::Xlsx) {
            return false;
        }

        if ($file->stamp !== DocumentStamp::Docx) {
            return true;
        }

        return $this->withoutStamp($file, (string) $this->storage->disk()->get($file->storage_path)) === null;
    }

    /**
     * These bytes with our cover page removed, or null if there is none to
     * remove — or none this recognises.
     *
     * **Asked of the bytes and not of the row**, which is a correction. It
     * used to be asked only of a file whose `stamp` column said `docx`, on
     * the reasoning that an unstamped file should never pay for a zip open.
     * That reasoning holds for `stampIsInTheWay()`, which runs on every file
     * row of every listing; it does not hold here, where this one file's zip
     * is about to be opened anyway — and the saving was bought at the cost
     * of the one case that matters.
     *
     * A cover page can be in a document whose row says `none`: replacing a
     * tracked file with a copy of another tracked document, or filing such a
     * copy, brings one in with the bytes, and the row is right to say this
     * document was never stamped. Keyed on the row, the editor showed that
     * cover as ordinary text — another document's tracking code, retypable,
     * and flattened into prose by the first save, after which nothing can
     * tell it from something the author wrote. `DocumentRegistrar` now lifts
     * such a cover out when the bytes are filed, which is where the defect
     * starts; this is the same answer one step later, for everything already
     * in storage.
     *
     * `remove()` is exact — it refuses anything it cannot prove this
     * application wrote — so asking it of an ordinary document is one zip
     * open and no change.
     */
    private function withoutStamp(File $file, string $bytes): ?string
    {
        return strtolower($file->extensionName()) === 'docx'
            ? $this->cover->remove($bytes)
            : null;
    }

    /** The one place a body is cleaned, so a draft and a commit cannot disagree. */
    private function clean(EditorFormat $format, string $body): string
    {
        return match ($format) {
            EditorFormat::Html => EditorHtml::sanitize($body),
            EditorFormat::Sheet => EditorGrid::encode($body),
            EditorFormat::Text => $body,
        };
    }

    /**
     * Refused here as well as at the door, and not as belt and braces.
     *
     * The ability can change between opening the editor and saving from it — a
     * share revoked, a document's uploader transferred, a file reclassified —
     * and the request that matters is this one. `FileManager::replace()` checks
     * again for the same reason; this one is first so an unsaveable draft is
     * never written.
     */
    private function assertEditable(User $actor, File $file): void
    {
        if ($this->mayEdit($actor, $file)) {
            return;
        }

        throw ValidationException::withMessages([
            'body' => $this->refusalFor($actor, $file) ?? 'You cannot edit that file.',
        ]);
    }

    /**
     * A scratch path on the managed disk, for the reason `ArchiveService`
     * gives: a real local path is needed, and `Storage::fake()` has to be able
     * to redirect it or a test run writes documents into a developer's
     * `storage/` and leaves them there.
     */
    private function scratch(string $extension): string
    {
        $relative = $this->paths->scratch('editor', $extension ?: 'tmp');
        $disk = $this->storage->disk();

        $disk->makeDirectory(dirname($relative));

        return $disk->path($relative);
    }
}
