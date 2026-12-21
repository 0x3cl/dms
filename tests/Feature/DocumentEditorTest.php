<?php

namespace Tests\Feature;

use App\Enums\ActivityAction;
use App\Enums\DocumentAction;
use App\Enums\DocumentStamp;
use App\Enums\DocumentVisibility;
use App\Enums\EditorFormat;
use App\Enums\GranteeType;
use App\Enums\ShareAbility;
use App\Models\ActivityLog;
use App\Models\Document;
use App\Models\DocumentLog;
use App\Models\DocumentType;
use App\Models\File;
use App\Models\FileEditDraft;
use App\Models\FileEditorImage;
use App\Models\Folder;
use App\Models\User;
use App\Services\Documents\DocumentRegistrar;
use App\Services\Documents\ExcelCoverSheet;
use App\Services\Documents\SpreadsheetConverter;
use App\Services\Documents\WordDocumentConverter;
use App\Services\Files\DocumentEditor;
use App\Services\Files\FileManager;
use App\Services\Files\FilePreview;
use App\Services\Files\FileStorage;
use App\Services\Files\FolderService;
use App\Services\Files\SharingService;
use App\Support\EditorGrid;
use App\Support\EditorHtml;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/**
 * The document editor, and the line between its two saves.
 *
 * Five properties are the ones a plausible refactor would break while
 * everything else still passed:
 *
 * - **an autosave is not a version.** It writes a draft row and changes nothing
 *   else: no version, no bytes, no trail, and nothing another reader can see.
 *   Collapsing the two buttons into one is the obvious simplification and it
 *   would produce a version history of keystrokes;
 * - **a commit is an ordinary replacement.** It goes through
 *   `FileManager::replace()`, so the version row, the activity row, the
 *   document's `FileReplaced` entry and the register's `file_name` all come
 *   from the one place that owns them — nothing about versioning is restated by
 *   the editor;
 * - **who may edit is who may replace.** The same rule, asked of the same
 *   method, including the one that says only a tracked document's uploader may
 *   swap the bytes its printed code names. A second answer here is a document
 *   somebody can type into and then cannot save;
 * - **the editor's markup is cleaned where it enters.** Script, event handlers
 *   and `javascript:` never reach the column, so no reader has to remember to
 *   be careful;
 * - **what the editor accepts, the converter can write back.** A tag admitted
 *   by the allowlist and lost by the round trip is formatting somebody applies,
 *   autosaves and then silently loses.
 */
class DocumentEditorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        Storage::fake('public');
    }

    // ------------------------------------------------------------- scaffolding

    private function staff(string $employeeId = '1001'): User
    {
        $user = User::factory()->create(['employee_id' => $employeeId]);
        $user->syncRoles([Roles::STAFF]);

        return $user;
    }

    private function root(User $user): Folder
    {
        return app(FolderService::class)->rootFor($user);
    }

    private function editor(): DocumentEditor
    {
        return app(DocumentEditor::class);
    }

    /** A real `.docx` on the disk, written by the converter itself. */
    private function wordFile(User $owner, string $html = '<h1>Memo</h1><p>Body.</p>'): File
    {
        $path = tempnam(sys_get_temp_dir(), 'docx').'.docx';

        app(WordDocumentConverter::class)->toDocx($html, $path);

        $file = app(FileStorage::class)->store(
            new UploadedFile(
                $path,
                'memo.docx',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                null,
                true,
            ),
            $this->root($owner),
            $owner,
        );

        @unlink($path);

        return $file;
    }

    private function textFile(User $owner, string $body = "line one\nline two\n"): File
    {
        return app(FileStorage::class)->store(
            UploadedFile::fake()->createWithContent('notes.txt', $body),
            $this->root($owner),
            $owner,
        );
    }

    /**
     * Does this file's `.docx` hold a cover page of ours?
     *
     * Asked of the archive's parts rather than by searching the bytes for the
     * tracking code: `word/document.xml` is deflated inside the zip, so the
     * code never appears in the file's bytes as text. The relationship
     * `WordCoverPage` mints for the symbol is the marker, and it is the same
     * one `remove()` recognises.
     */
    /** `word/document.xml` of a stored Word file, as text. */
    private function mainPartOf(File $file): string
    {
        $path = tempnam(sys_get_temp_dir(), 'part');

        try {
            file_put_contents($path, (string) Storage::disk(FileStorage::DISK)->get($file->storage_path));

            $zip = new ZipArchive;

            if ($zip->open($path) !== true) {
                return '';
            }

            $xml = (string) $zip->getFromName('word/document.xml');
            $zip->close();

            return $xml;
        } finally {
            @unlink($path);
        }
    }

    private function carriesCoverPage(File $file): bool
    {
        $path = tempnam(sys_get_temp_dir(), 'check');

        try {
            file_put_contents($path, (string) Storage::disk(FileStorage::DISK)->get($file->storage_path));

            $zip = new ZipArchive;

            if ($zip->open($path) !== true) {
                return false;
            }

            $rels = $zip->getFromName('word/_rels/document.xml.rels');
            $media = $zip->getFromName('word/media/doctrack-code.png');
            $zip->close();

            return is_string($rels) && str_contains($rels, 'rIdDocTrackCode') && is_string($media);
        } finally {
            @unlink($path);
        }
    }

    private function trackedDocument(User $owner, File $file, string $visibility = 'private'): Document
    {
        return app(DocumentRegistrar::class)->register(
            $file,
            DocumentType::query()->where('is_active', true)->firstOrFail(),
            'Office Memo',
            DocumentVisibility::from($visibility),
            [],
            $owner,
        );
    }

    // --------------------------------------------------------- what is editable

    public function test_word_text_and_workbooks_are_editable_and_nothing_else_is(): void
    {
        $this->assertSame(EditorFormat::Html, EditorFormat::forExtension('docx'));
        $this->assertSame(EditorFormat::Sheet, EditorFormat::forExtension('xlsx'));
        $this->assertSame(EditorFormat::Text, EditorFormat::forExtension('txt'));
        $this->assertSame(EditorFormat::Text, EditorFormat::forExtension('md'));

        /*
         * **A `.csv` stays text, and that is a choice rather than an
         * oversight.** It would open perfectly well in the grid, and opening
         * it there would cost the one thing it has that a workbook does not:
         * an exact round trip. A comma-separated file saved through a grid
         * comes back with this application's quoting, this application's line
         * endings and this application's idea of what `007` means — so it is
         * held as its own characters, and `isExact()` tells the page to say
         * so.
         */
        $this->assertSame(EditorFormat::Text, EditorFormat::forExtension('csv'));

        /*
         * The legacy OLE2 containers are refusals because nothing here reads
         * one. **`.xlsm` is the sharper case**: it is OOXML and this could
         * read it perfectly well, and a macro workbook re-written without its
         * macros is a working file turned into a broken one — invisible until
         * somebody presses the button that is no longer there.
         */
        foreach (['doc', 'xls', 'xlsm', 'pdf', 'png', 'zip'] as $extension) {
            $this->assertNull(
                EditorFormat::forExtension($extension),
                "{$extension} must not open in the document editor",
            );
        }
    }

    public function test_a_file_above_the_ceiling_is_not_editable(): void
    {
        $owner = $this->staff();
        $file = $this->textFile($owner);

        $this->assertTrue($this->editor()->mayEdit($owner, $file));

        /*
         * The ceiling is about *saving*, not rendering: the editor holds the
         * whole document and a commit writes the whole document back, so a file
         * it could only partly load would be truncated by its own save.
         */
        $file->update(['size_bytes' => DocumentEditor::MAX_BYTES + 1]);

        $this->assertFalse($this->editor()->mayEdit($owner, $file->refresh()));
        $this->assertStringContainsString('too large', (string) $this->editor()->refusalFor($owner, $file));
    }

    public function test_a_stamped_word_document_is_edited_without_its_cover_page(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner, '<h1>Memo</h1><p>The body.</p>');
        $document = $this->trackedDocument($owner, $file);

        // The real mark, drawn by the registrar exactly as an upload draws it.
        app(DocumentRegistrar::class)->stampFile($document, $file->refresh());

        $file->refresh();

        $this->assertSame(DocumentStamp::Docx, $file->stamp);
        $this->assertTrue(
            $this->editor()->mayEdit($owner, $file),
            'a stamped Word document is editable, because its cover page can be lifted out',
        );

        /*
         * **The cover page is this application's mark, not the author's
         * content**, so the editor must not show it as editable text: the
         * symbol is an image this cannot hold, and the code would become a
         * paragraph anybody could retype or delete.
         */
        $body = $this->editor()->read($file, EditorFormat::Html);

        $this->assertStringContainsString('The body.', $body);
        $this->assertStringNotContainsString($document->code, $body);
        $this->assertStringNotContainsString('Office Memo', $body);
    }

    /**
     * A cover page naming **another** document is lifted out too.
     *
     * The strip used to be keyed on `files.stamp`, which is a statement
     * about a mark *this* document was given. Replacing a tracked Word file
     * with a copy of another tracked one — or filing such a copy — brings a
     * cover page in with the bytes while the row honestly says `none`, so
     * the editor showed somebody else's tracking code as ordinary editable
     * text and flattened it into prose on the first save. After that nothing
     * can tell it from something the author wrote, which is why this is
     * asserted at the read rather than at the commit.
     */
    public function test_a_cover_page_from_another_document_is_never_editable(): void
    {
        $owner = $this->staff();

        $theirs = $this->wordFile($owner, '<p>Theirs.</p>');
        $theirDocument = $this->trackedDocument($owner, $theirs);
        app(DocumentRegistrar::class)->stampFile($theirDocument, $theirs->refresh());

        $stampedBytes = (string) Storage::disk(FileStorage::DISK)->get($theirs->refresh()->storage_path);

        // Somebody replaces their own tracked document's bytes with that copy.
        // The row is right to say `none`: this document was never stamped.
        $mine = $this->wordFile($owner, '<p>Mine.</p>');
        $myDocument = $this->trackedDocument($owner, $mine);
        Storage::disk(FileStorage::DISK)->put($mine->storage_path, $stampedBytes);
        $mine->update(['stamp' => DocumentStamp::None]);

        $body = $this->editor()->read($mine->refresh(), EditorFormat::Html);

        $this->assertStringNotContainsString(
            $theirDocument->code,
            $body,
            'another document\'s tracking code must never be editable text',
        );
        $this->assertStringContainsString('Theirs.', $body, 'the document underneath the cover is still the document');
        $this->assertNotSame($myDocument->code, $theirDocument->code);
    }

    /**
     * And the bytes are cleaned where they are filed, which is where the
     * defect above actually starts.
     *
     * `stampFile()` lifts an incoming cover out **before** the `$wanted`
     * check, because declining a stamp means "these bytes carry no code" and
     * leaving another document's code in them makes that false. With
     * `$wanted` true it also stops a second cover being drawn on the first.
     */
    public function test_filing_bytes_that_already_carry_a_cover_strips_it(): void
    {
        $owner = $this->staff();

        $theirs = $this->wordFile($owner, '<p>Theirs.</p>');
        $theirDocument = $this->trackedDocument($owner, $theirs);
        app(DocumentRegistrar::class)->stampFile($theirDocument, $theirs->refresh());

        $stampedBytes = (string) Storage::disk(FileStorage::DISK)->get($theirs->refresh()->storage_path);

        $mine = $this->wordFile($owner, '<p>Mine.</p>');
        $myDocument = $this->trackedDocument($owner, $mine);
        Storage::disk(FileStorage::DISK)->put($mine->storage_path, $stampedBytes);

        // Declined: no mark of our own is drawn, and theirs must still go.
        app(DocumentRegistrar::class)->stampFile($myDocument, $mine->refresh(), false);

        /*
         * Asserted on `word/document.xml`, which is where the cover block
         * is, and not with `carriesCoverPage()`: `remove()` takes the
         * paragraphs out and deliberately leaves the media part and its
         * relationship behind, since an unreferenced image in the zip is
         * inert where a half-rewritten relationships part is a document
         * Word calls unreadable.
         */
        $this->assertStringNotContainsString(
            $theirDocument->code,
            $this->mainPartOf($mine->refresh()),
            'a cover page that arrived with the bytes is removed even when no stamp was asked for',
        );
        $this->assertSame(DocumentStamp::None, $mine->stamp);
    }

    /**
     * A table's rules survive the round trip, both ways.
     *
     * The editor's own stylesheet used to draw borders on every table while
     * `toDocx()` wrote none — PHPWord builds `w:tblBorders` from
     * `border="1"` and from a CSS `border` not at all — so a document came
     * back out of a save looking unlike the one that went in, and the
     * preview beside the editor was the screen telling the truth. Asserted
     * over three passes, because the question is whether the subset is
     * stated once in both directions and not whether one write happened to
     * work.
     */
    public function test_a_tables_rules_survive_being_edited(): void
    {
        $converter = app(WordDocumentConverter::class);
        $body = EditorHtml::sanitize(
            '<table border="1"><tr><td>Ruled</td></tr></table><table><tr><td>Plain</td></tr></table>',
        );

        $this->assertStringContainsString('<table border="1">', $body, 'the sanitiser admits a table rule');

        for ($pass = 1; $pass <= 3; $pass++) {
            $path = tempnam(sys_get_temp_dir(), 'rules').'.docx';

            try {
                $converter->toDocx($body, $path, 'portrait', 'letter');

                $body = EditorHtml::sanitize($converter->toHtml($path));

                $this->assertStringContainsString('<table border="1">', $body, "pass {$pass}: the ruled table is still ruled");
                $this->assertStringContainsString('Plain', $body, "pass {$pass}: the plain table is still there");
                $this->assertSame(
                    1,
                    substr_count($body, 'border="1"'),
                    "pass {$pass}: the plain table did not acquire rules it never had",
                );
            } finally {
                @unlink($path);
            }
        }
    }

    public function test_a_commit_redraws_the_mark_it_lifted_out(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner, '<p>Before.</p>');
        $document = $this->trackedDocument($owner, $file);

        app(DocumentRegistrar::class)->stampFile($document, $file->refresh());

        $this->actingAs($owner)->post(route('files.editor.commit'), [
            'public_id' => $file->public_id,
            'format' => 'html',
            'body' => '<p>After.</p>',
        ])->assertRedirect();

        $file->refresh();

        $this->assertSame(2, $file->versionNumber());

        /*
         * The other half of the strip. The bytes the editor wrote carry no
         * mark at all, so a fresh one has to be drawn — otherwise a printed
         * tracking code would point at a version that no longer states it.
         */
        $this->assertSame(DocumentStamp::Docx, $file->stamp);
        $this->assertTrue($this->carriesCoverPage($file), 'the new version must carry a freshly drawn cover page');

        // And the edit is in there, once, without the previous cover's text.
        $reopened = $this->editor()->read($file, EditorFormat::Html);
        $this->assertStringContainsString('After.', $reopened);
        $this->assertStringNotContainsString('Before.', $reopened);
        $this->assertStringNotContainsString($document->code, $reopened);
    }

    public function test_an_unstamped_document_stays_unstamped_after_an_edit(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner, '<p>Plain.</p>');
        $this->trackedDocument($owner, $file);

        $this->assertSame(DocumentStamp::None, $file->stamp);

        $this->actingAs($owner)->post(route('files.editor.commit'), [
            'public_id' => $file->public_id,
            'format' => 'html',
            'body' => '<p>Edited.</p>',
        ])->assertRedirect();

        // An edit is not the moment to start marking a file nobody asked to
        // have marked, so `$wanted` follows what the superseded version
        // carried rather than defaulting to true.
        $this->assertSame(DocumentStamp::None, $file->refresh()->stamp);
    }

    public function test_a_mark_the_editor_cannot_lift_out_is_refused_with_a_reason(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner);
        $this->trackedDocument($owner, $file);

        /*
         * The row claims a cover page and the bytes hold none this
         * recognises — a document stamped by some earlier shape of that code,
         * or by something else. Editing it would flatten a printed tracking
         * code into prose, so it is refused and the alternative is named.
         */
        $file->update(['stamp' => DocumentStamp::Docx]);

        $this->assertFalse($this->editor()->mayEdit($owner, $file->refresh()));
        $this->assertStringContainsString('cannot lift out and redraw', (string) $this->editor()->refusalFor($owner, $file));
    }

    public function test_only_a_tracked_documents_uploader_may_edit_it(): void
    {
        $uploader = $this->staff();
        $holder = $this->staff('1002');
        $file = $this->wordFile($uploader);
        $this->trackedDocument($uploader, $file);

        // A manage share reaches Rename, which is what a replacement answers
        // to — and must not reach the bytes a printed tracking code names.
        app(SharingService::class)->share($file, GranteeType::User, $holder->id, ShareAbility::Manage, $uploader);

        $this->assertTrue($this->editor()->mayEdit($uploader, $file));
        $this->assertFalse($this->editor()->mayEdit($holder, $file));

        /*
         * The same answer as the replacement's own, asked of the same method.
         * This is the assertion that stops the editor growing a second rule.
         */
        $this->assertSame(
            app(FileManager::class)->mayReplace($holder, $file),
            $this->editor()->mayEdit($holder, $file),
        );
    }

    // ------------------------------------------------------------------ opening

    public function test_the_editor_page_opens_on_the_current_contents(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner, '<h1>Memo</h1><p>Body.</p>');

        $this->actingAs($owner)
            ->get(route('files.editor', ['file' => $file->public_id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('files/editor', false)
                ->where('format', 'html')
                ->where('can.save', true)
                ->where('is_exact', false)
                ->where('body', fn (string $body): bool => str_contains($body, 'Memo')));
    }

    public function test_plain_text_opens_exactly_as_it_is_stored(): void
    {
        $owner = $this->staff();
        $file = $this->textFile($owner, "alpha\nbeta\n");

        $this->assertSame("alpha\nbeta\n", $this->editor()->read($file, EditorFormat::Text));

        $this->actingAs($owner)
            ->get(route('files.editor', ['file' => $file->public_id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('format', 'text')
                // The one format where a save keeps the file byte for byte, so
                // the page says so rather than warning about a rebuild.
                ->where('is_exact', true)
                ->where('body', "alpha\nbeta\n"));
    }

    public function test_a_stranger_gets_a_404_rather_than_a_refusal(): void
    {
        $owner = $this->staff();
        $stranger = $this->staff('1002');
        $file = $this->textFile($owner);

        // "You may not edit this" and "there is no such file" must be
        // indistinguishable, or the difference confirms the identifier exists.
        $this->actingAs($stranger)
            ->get(route('files.editor', ['file' => $file->public_id]))
            ->assertNotFound();
    }

    // ----------------------------------------------------------- the two saves

    public function test_an_autosave_writes_a_draft_and_changes_nothing_else(): void
    {
        $owner = $this->staff();
        $file = $this->textFile($owner, "original\n");
        $storedPath = $file->storage_path;

        $this->actingAs($owner)
            ->postJson(route('files.editor.draft'), [
                'public_id' => $file->public_id,
                'format' => 'text',
                'body' => "edited\n",
            ])
            ->assertOk()
            ->assertJsonStructure(['saved_at', 'base_version', 'current_version']);

        $file->refresh();

        // Not a version, not bytes, and not a trail entry — which is the whole
        // reason a draft is a row of its own.
        $this->assertSame(1, $file->versionNumber());
        $this->assertSame(0, $file->versions()->count());
        $this->assertSame("original\n", Storage::disk(FileStorage::DISK)->get($storedPath));
        $this->assertSame(0, ActivityLog::query()->where('action', ActivityAction::VersionReplaced)->count());

        $draft = FileEditDraft::query()->firstOrFail();
        $this->assertSame("edited\n", $draft->body);
        $this->assertSame(1, $draft->base_version);
    }

    public function test_a_second_autosave_replaces_the_first(): void
    {
        $owner = $this->staff();
        $file = $this->textFile($owner);

        foreach (['one', 'two', 'three'] as $body) {
            $this->actingAs($owner)->postJson(route('files.editor.draft'), [
                'public_id' => $file->public_id,
                'format' => 'text',
                'body' => $body,
            ])->assertOk();
        }

        // A draft is the current state of an edit, never a history of one.
        $this->assertSame(1, FileEditDraft::query()->count());
        $this->assertSame('three', FileEditDraft::query()->firstOrFail()->body);
    }

    public function test_a_draft_is_private_to_its_author(): void
    {
        $owner = $this->staff();
        $other = $this->staff('1002');
        $file = $this->textFile($owner);

        app(SharingService::class)->share($file, GranteeType::User, $other->id, ShareAbility::Manage, $owner);

        $this->editor()->saveDraft($owner, $file, EditorFormat::Text, 'mine');

        /*
         * `unique(file_id, user_id)` is the schema's half of this; the other
         * half is that nothing ever looks a draft up by file alone. A shared
         * draft would mean one person's half-finished sentence becoming
         * another's starting point, with whoever saved last discarding the
         * other's work.
         */
        $this->assertNull($this->editor()->draftFor($other, $file));
        $this->assertSame('mine', $this->editor()->draftFor($owner, $file)?->body);
    }

    public function test_saving_a_version_supersedes_the_bytes_through_the_one_door(): void
    {
        $owner = $this->staff();
        $file = $this->textFile($owner, "original\n");
        $publicId = $file->public_id;

        $this->editor()->saveDraft($owner, $file, EditorFormat::Text, "edited\n");

        $this->actingAs($owner)
            ->post(route('files.editor.commit'), [
                'public_id' => $file->public_id,
                'format' => 'text',
                'body' => "edited\n",
                'note' => 'Reworded paragraph 2',
            ])
            ->assertRedirect();

        $file->refresh();

        $this->assertSame(2, $file->versionNumber());
        $this->assertSame($publicId, $file->public_id, 'the file keeps its identity, so its URL and its code survive');
        $this->assertSame("edited\n", Storage::disk(FileStorage::DISK)->get($file->storage_path));
        $this->assertSame(1, $file->versions()->count());
        $this->assertSame('Reworded paragraph 2', $file->version_note);

        // The replacement's own activity row, written by FileManager and not
        // by the editor — which is what proves nothing was restated here.
        $this->assertSame(1, ActivityLog::query()->where('action', ActivityAction::VersionReplaced)->count());

        // And the draft is gone, because the edit ended.
        $this->assertSame(0, FileEditDraft::query()->count());
    }

    public function test_a_failed_commit_keeps_the_draft(): void
    {
        $owner = $this->staff();
        $stranger = $this->staff('1002');
        $file = $this->textFile($owner);

        $this->editor()->saveDraft($owner, $file, EditorFormat::Text, 'work in progress');

        /*
         * The one outcome an editor may never produce is a refusal that also
         * loses the text, which is why the draft is deleted after the commit
         * rather than before it.
         */
        $this->actingAs($stranger)
            ->post(route('files.editor.commit'), [
                'public_id' => $file->public_id,
                'format' => 'text',
                'body' => 'overwritten',
            ])
            ->assertSessionHasErrors();

        $this->assertSame('work in progress', $this->editor()->draftFor($owner, $file)?->body);
        $this->assertSame(1, $file->refresh()->versionNumber());
    }

    public function test_a_tracked_documents_trail_records_the_new_version(): void
    {
        $owner = $this->staff();
        $file = $this->textFile($owner, "original\n");
        $document = $this->trackedDocument($owner, $file);

        $this->editor()->commit($owner, $file, EditorFormat::Text, "edited\n", 'Fixed the annex');

        /*
         * For a tracked document the file *is* the document, so a reader who
         * acted on version 1 has to be able to learn that version 2 exists.
         * Written by FileManager, through the editor's commit, exactly as a
         * replacement from any other door writes it.
         */
        $this->assertTrue(
            DocumentLog::query()
                ->where('document_id', $document->id)
                ->where('action', DocumentAction::FileReplaced)
                ->where('version', 2)
                ->exists(),
        );
    }

    public function test_a_stale_draft_is_reported_and_not_resolved(): void
    {
        $owner = $this->staff();
        $file = $this->textFile($owner, "v1\n");

        $this->editor()->saveDraft($owner, $file, EditorFormat::Text, "my afternoon\n");

        // Somebody replaces the file from another door while the draft sits here.
        app(FileManager::class)->replace(
            $owner,
            $file,
            UploadedFile::fake()->createWithContent('notes.txt', "v2 from elsewhere\n"),
        );

        $draft = $this->editor()->draftFor($owner, $file->refresh());

        $this->assertTrue($draft->isStale($file));

        // Stated on the page, never decided for them: which of the two to keep
        // is not a question a program can answer.
        $this->actingAs($owner)
            ->get(route('files.editor', ['file' => $file->public_id]))
            ->assertInertia(fn ($page) => $page
                ->where('draft.is_stale', true)
                ->where('draft.base_version', 1)
                ->where('file.version', 2));
    }

    public function test_discarding_a_draft_leaves_every_version_alone(): void
    {
        $owner = $this->staff();
        $file = $this->textFile($owner, "stored\n");

        $this->editor()->saveDraft($owner, $file, EditorFormat::Text, "typed\n");

        $this->actingAs($owner)
            ->deleteJson(route('files.editor.discard'), ['public_id' => $file->public_id])
            ->assertOk();

        $this->assertSame(0, FileEditDraft::query()->count());
        $this->assertSame(1, $file->refresh()->versionNumber());
        $this->assertSame("stored\n", Storage::disk(FileStorage::DISK)->get($file->storage_path));
    }

    // -------------------------------------------------------------- the markup

    public function test_markup_is_cleaned_where_it_enters(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner);

        $hostile = '<p onclick="steal()">text</p>'
            .'<script>alert(1)</script>'
            .'<a href="javascript:alert(1)">link</a>'
            .'<img src="data:image/png;base64,AAAA">'
            .'<iframe src="https://elsewhere.test"></iframe>';

        $draft = $this->editor()->saveDraft($owner, $file, EditorFormat::Html, $hostile);

        /*
         * Asserted against the **column**, not against a render. Cleaning on
         * the way in means what is stored is already safe and no reader has to
         * remember to be careful — the arrangement that fails the first time
         * somebody adds a second reader.
         */
        foreach (['onclick', '<script', 'javascript:', '<img', '<iframe'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $draft->body);
        }

        // The words somebody typed survive; only the markup around them goes.
        $this->assertStringContainsString('text', $draft->body);
        $this->assertStringContainsString('link', $draft->body);
    }

    public function test_the_allowlist_is_exactly_what_a_word_document_can_carry_back(): void
    {
        $html = '<h1>Heading</h1><h2>Sub</h2>'
            .'<p align="center">Marks: <strong>bold</strong>, <em>italic</em>, <u>under</u>, <s>struck</s>.</p>'
            .'<ul><li>bullet<ul><li>nested</li></ul></li></ul>'
            .'<ol><li>numbered</li></ol>'
            .'<p>A <a href="https://ptri.dost.gov.ph">link</a>.</p>'
            .'<table><tr><td><p>A</p></td><td><p>B</p></td></tr></table>';

        $converter = app(WordDocumentConverter::class);
        $path = tempnam(sys_get_temp_dir(), 'docx').'.docx';

        try {
            $converter->toDocx(EditorHtml::sanitize($html), $path);
            $back = EditorHtml::sanitize($converter->toHtml($path));

            /*
             * **A tag the editor accepts and the converter loses is formatting
             * somebody applies, autosaves and then silently loses on save.**
             * This is the property that keeps the toolbar honest, so it is
             * asserted over the vocabulary rather than against a fixed string.
             */
            foreach (['<h1>', '<h2>', 'align="center"', '<strong>', '<em>', '<u>', '<s>',
                '<ul>', '<ol>', '<li>', 'href="https://ptri.dost.gov.ph"', '<table>', '<td>'] as $carried) {
                $this->assertStringContainsString($carried, $back, "a .docx must carry {$carried} back");
            }

            // And it is stable: a second pass changes nothing, so re-opening
            // and re-saving a document does not drift its markup.
            $second = tempnam(sys_get_temp_dir(), 'docx').'.docx';
            $converter->toDocx($back, $second);
            $this->assertSame($back, EditorHtml::sanitize($converter->toHtml($second)));
            @unlink($second);
        } finally {
            @unlink($path);
        }
    }

    /**
     * A page break is a decision about the paper, and it has to survive.
     *
     * `<hr>` is the editor's spelling of one, `addPageBreak()` is the
     * document's, and PHPWord's reader hands a break back as *two* elements —
     * the break and the paragraph it was read out of — so a converter that
     * forgot the second would grow an empty paragraph on every save.
     */
    public function test_a_page_break_survives_the_round_trip(): void
    {
        $html = '<p>One</p><hr><h1>Chapter two</h1><p>Two</p><hr><p>Three</p>';

        $converter = app(WordDocumentConverter::class);
        $path = tempnam(sys_get_temp_dir(), 'docx').'.docx';
        $second = tempnam(sys_get_temp_dir(), 'docx').'.docx';

        try {
            $converter->toDocx(EditorHtml::sanitize($html), $path);
            $back = EditorHtml::sanitize($converter->toHtml($path));

            $this->assertSame(2, substr_count($back, '<hr>'), 'both page breaks come back');
            $this->assertStringContainsString('<p>One</p><hr><h1>Chapter two</h1>', $back);

            // Stable: a save of what was read changes nothing, so a document
            // does not grow a paragraph or a break on each open.
            $converter->toDocx($back, $second);
            $this->assertSame($back, EditorHtml::sanitize($converter->toHtml($second)));

            // And the file says so in Word's own terms.
            $zip = new ZipArchive;
            $zip->open($path);
            $xml = (string) $zip->getFromName('word/document.xml');
            $zip->close();

            $this->assertSame(2, substr_count($xml, '<w:br w:type="page"/>'));
        } finally {
            @unlink($path);
            @unlink($second);
        }
    }

    /**
     * A line break inside a paragraph, which used to vanish on save.
     *
     * PHPWord writes one as a bare `<w:br/>` beside the runs rather than in
     * one, and its own reader walks `w:br` only inside a `w:r` — so the break
     * it had just written was invisible on the next open, and the editor lost
     * every one of them the moment a document was reopened.
     */
    /**
     * Which way up the paper is, kept.
     *
     * Orientation is a property of the section and of nothing in the body, so
     * it travels beside the markup rather than in it — and a save that kept
     * the text and dropped the setting would reopen somebody's landscape
     * document as portrait.
     */
    public function test_the_page_orientation_survives_the_round_trip(): void
    {
        $converter = app(WordDocumentConverter::class);
        $path = tempnam(sys_get_temp_dir(), 'docx').'.docx';

        try {
            $converter->toDocx('<p>Wide.</p>', $path, 'landscape');

            $this->assertSame('landscape', $converter->orientationOf($path));

            $converter->toDocx('<p>Tall.</p>', $path);

            $this->assertSame('portrait', $converter->orientationOf($path));
        } finally {
            @unlink($path);
        }
    }

    /**
     * The sheet, kept — and kept whichever way up the paper is.
     *
     * The paper is matched on its long side, so the answer cannot depend on
     * the orientation: a landscape A4 document that read back as Letter would
     * reopen on a page a quarter-inch narrower than the one it is written on,
     * and every page break the editor drew would be in the wrong place.
     */
    public function test_the_paper_size_survives_the_round_trip(): void
    {
        $converter = app(WordDocumentConverter::class);
        $path = tempnam(sys_get_temp_dir(), 'docx').'.docx';

        try {
            foreach (array_keys(WordDocumentConverter::PAPERS) as $paper) {
                foreach (WordDocumentConverter::ORIENTATIONS as $way) {
                    $converter->toDocx('<p>Filed.</p>', $path, $way, $paper);

                    $this->assertSame($paper, $converter->paperOf($path), $paper.' '.$way);
                    $this->assertSame($way, $converter->orientationOf($path), $paper.' '.$way);
                }
            }

            // A sheet nobody offers is drawn as the commonest one rather than
            // refused: the editor has to draw some page.
            $converter->toDocx('<p>Filed.</p>', $path, 'portrait', 'foolscap');

            $this->assertSame('letter', $converter->paperOf($path));
        } finally {
            @unlink($path);
        }
    }

    public function test_a_line_break_inside_a_paragraph_survives_a_save(): void
    {
        $converter = app(WordDocumentConverter::class);
        $path = tempnam(sys_get_temp_dir(), 'docx').'.docx';

        try {
            $converter->toDocx(EditorHtml::sanitize('<p>Three<br>and a line break</p>'), $path);

            $this->assertStringContainsString('<br>', $converter->toHtml($path));
        } finally {
            @unlink($path);
        }
    }

    /**
     * A page break exists between blocks and nowhere else.
     *
     * Half a break inside a table cell is not something Word can express, and
     * it is not something the writer could cut the fragment at without
     * shredding the table around it. The gate is the sanitiser, not the page.
     */
    public function test_a_page_break_is_refused_inside_a_table(): void
    {
        $cleaned = EditorHtml::sanitize('<table><tr><td><hr>Cell</td></tr></table>');

        $this->assertStringNotContainsString('<hr>', $cleaned);
        $this->assertStringContainsString('Cell', $cleaned);
    }

    public function test_editing_a_word_document_keeps_what_was_typed(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner, '<p>Before.</p>');

        $this->editor()->commit(
            $owner,
            $file,
            EditorFormat::Html,
            '<h1>After</h1><p>Rewritten body.</p>',
        );

        $file->refresh();

        $this->assertSame(2, $file->versionNumber());

        $reopened = $this->editor()->read($file, EditorFormat::Html);

        $this->assertStringContainsString('<h1>After</h1>', $reopened);
        $this->assertStringContainsString('Rewritten body.', $reopened);
        $this->assertStringNotContainsString('Before.', $reopened);
    }

    // ----------------------------------------------------- where it is offered

    public function test_the_preview_descriptor_offers_the_editor_once_and_never_to_a_link(): void
    {
        $owner = $this->staff();
        $reader = $this->staff('1002');
        $file = $this->textFile($owner);

        $preview = app(FilePreview::class);

        $this->assertNotNull($preview->describe($file, $owner)['editor_url']);

        // Somebody who may read and not replace is offered nothing.
        app(SharingService::class)->share($file, GranteeType::User, $reader->id, ShareAbility::View, $owner);
        $this->assertNull($preview->describe($file->refresh(), $reader)['editor_url']);

        /*
         * And never through a share link. A token is a credential for reading
         * bytes; nothing about holding one says who is writing.
         */
        $link = app(SharingService::class)->createLink($file, ShareAbility::Download, $owner);
        $this->assertNull($preview->describe($file->refresh(), $owner, $link)['editor_url']);
    }

    public function test_a_superseded_version_is_never_editable(): void
    {
        $owner = $this->staff();
        $file = $this->textFile($owner, "v1\n");

        app(FileManager::class)->replace(
            $owner,
            $file,
            UploadedFile::fake()->createWithContent('notes.txt', "v2\n"),
        );

        $file->refresh();
        $first = $file->versions()->where('version', 1)->firstOrFail();

        /*
         * A replacement is written on top of whatever is current, so editing a
         * superseded version and saving would silently discard what replaced
         * it. Bringing an old version back is `revertTo()`, from the version
         * history, where the act is named for what it is.
         */
        $preview = app(FilePreview::class);

        $this->assertNotNull($preview->describe($file, $owner)['editor_url']);
        $this->assertNull($preview->describe($file, $owner, null, $first)['editor_url']);
    }

    /**
     * A save ends the edit, and lands where the reader opened it from.
     *
     * It used to re-render the editor, which is tidy and wrong: somebody who
     * has just said "this is the version" is done with the document, and
     * leaving them on the writing surface invites a second edit of bytes they
     * have already published. The page sends the target because only the page
     * knows where it was opened from — the editor is reachable from a file
     * row, a preview modal, a document page and a bookmark, and the server can
     * only ever guess between them.
     */
    public function test_a_saved_version_returns_to_where_the_editor_was_opened_from(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner, '<p>Before.</p>');

        $this->actingAs($owner)->post(route('files.editor.commit'), [
            'public_id' => $file->public_id,
            'format' => 'html',
            'body' => '<p>After.</p>',
            'return_to' => '/files?folder=abc123',
        ])->assertRedirect('/files?folder=abc123')->assertSessionHas('success');
    }

    /**
     * A return target may not pin a version, and the save is what makes that
     * true.
     *
     * The document page and the preview both take `?version=N`, and the note
     * of where the editor was opened from is written **before** the edit — so
     * somebody who opened the editor from version 1 was redirected back to
     * version 1 after saving version 2. The page then rendered the bytes they
     * had just replaced and called them current, which is indistinguishable
     * from a save that silently did nothing, and is what was reported.
     *
     * Everything else in the query survives, because a filter, a tab or a
     * scroll target is still where the reader was.
     */
    public function test_a_saved_version_does_not_return_to_the_version_it_superseded(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner, '<p>Before.</p>');
        $document = $this->trackedDocument($owner, $file);

        $this->actingAs($owner)->post(route('files.editor.commit'), [
            'public_id' => $file->public_id,
            'format' => 'html',
            'body' => '<p>After.</p>',
            'return_to' => '/documents/view/'.$document->code.'?version=1&tab=trail',
        ])->assertRedirect('/documents/view/'.$document->code.'?tab=trail');

        $this->assertSame(2, $file->refresh()->versionNumber());
    }

    /**
     * And a target that is only a version comes back as the bare path, rather
     * than as a path with a stray `?`.
     */
    public function test_a_return_target_of_only_a_version_loses_the_query(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner, '<p>Before.</p>');

        $this->actingAs($owner)->post(route('files.editor.commit'), [
            'public_id' => $file->public_id,
            'format' => 'html',
            'body' => '<p>After.</p>',
            'return_to' => '/files/editor/'.$file->public_id.'?version=3',
        ])->assertRedirect('/files/editor/'.$file->public_id);
    }

    /**
     * A return target is a redirect, and a redirect taken from the request is
     * an open redirect unless the server narrows it.
     *
     * Each of these reads as a path to somebody skimming and is not one —
     * `//host` is protocol-relative, a scheme is a scheme, and a backslash is
     * a path separator to enough user agents to matter. All of them fall back
     * to the server's own answer, which is where Back goes.
     */
    public function test_a_return_target_that_is_not_a_path_on_this_site_is_refused(): void
    {
        $owner = $this->staff();

        foreach (['//evil.example/x', 'https://evil.example', '/\evil.example', 'javascript:alert(1)'] as $hostile) {
            $file = $this->wordFile($owner, '<p>Before.</p>');

            $response = $this->actingAs($owner)->post(route('files.editor.commit'), [
                'public_id' => $file->public_id,
                'format' => 'html',
                'body' => '<p>After.</p>',
                'return_to' => $hostile,
            ])->assertRedirect();

            $this->assertStringStartsWith(
                config('app.url'),
                $response->headers->get('Location'),
                "a return target of {$hostile} must not decide where this lands",
            );
            $this->assertStringNotContainsString('evil.example', (string) $response->headers->get('Location'));
        }
    }

    /** With nothing sent — a bookmark, a reload — the server's own guess answers. */
    public function test_a_commit_with_no_return_target_falls_back_to_the_servers_answer(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner, '<p>Before.</p>');
        $document = $this->trackedDocument($owner, $file);

        $this->actingAs($owner)->post(route('files.editor.commit'), [
            'public_id' => $file->public_id,
            'format' => 'html',
            'body' => '<p>After.</p>',
        ])->assertRedirect(route('documents.show', $document));
    }
    // ------------------------------------------------------------- pictures

    /**
     * A real PNG, drawn rather than fixtured — and deliberately over a
     * kilobyte.
     *
     * `UploadPolicy` has a minimum as well as a maximum, and a picture placed
     * in a document goes through the **whole** policy rather than a relaxed
     * version of it: one policy with no per-caller carve-outs is the rule this
     * application already settled when it collapsed the document and file
     * scopes into one row. A fixture small enough to paste into this file
     * would be testing a gate that is not the one in force.
     */
    private function pngBytes(int $side = 120): string
    {
        $image = imagecreatetruecolor($side, $side);

        /*
         * Noise, because a flat colour compresses to a few hundred bytes and
         * the policy's *minimum* is the point — and deliberately
         * incompressible noise, because the *maximum* is the point too: the
         * large fixture has to come out past PCRE's backtrack limit once it
         * is base64, which a smooth gradient never does however big it is.
         * Deterministic, so two calls hash the same.
         */
        for ($x = 0; $x < $side; $x++) {
            for ($y = 0; $y < $side; $y++) {
                imagesetpixel($image, $x, $y, (($x * 1103515245) ^ ($y * 12345) ^ ($x * $y * 2654435761)) & 0xFFFFFF);
            }
        }

        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    private function wordFileWithPicture(User $owner): File
    {
        return $this->wordFile(
            $owner,
            '<p>Before</p><p><img src="data:image/png;base64,'.base64_encode($this->pngBytes()).'"></p><p>After</p>',
        );
    }

    /**
     * A picture in a Word document opens as a picture, stored and served by us.
     *
     * The assertion that matters is the **absence** of `data:` in the body.
     * Carrying the bytes inline is the obvious implementation and it is the
     * one this design refuses: the column is written every two seconds, so an
     * inline picture is megabytes of base64 on every autosave and then in a
     * `.docx` built from it, with no upload policy anywhere in the path.
     */
    public function test_a_picture_in_a_document_becomes_a_stored_image(): void
    {
        $owner = $this->staff();
        $file = $this->wordFileWithPicture($owner);

        $body = $this->editor()->read($file, EditorFormat::Html, $owner);

        $image = FileEditorImage::query()->where('file_id', $file->id)->sole();

        $this->assertStringNotContainsString('data:', $body);
        $this->assertStringContainsString('<img src="/files/editor/image/'.$image->public_id.'"', $body);
        $this->assertSame(hash('sha256', $this->pngBytes()), $image->sha256);
        $this->assertTrue(Storage::disk(FileStorage::DISK)->exists($image->storage_path));
    }

    /**
     * Opening the same document twice stores its pictures once.
     *
     * Without `unique(file_id, sha256)` and the read that uses it, a document
     * opened forty times would cost forty copies of its letterhead — and
     * every stale copy would still be served, because nothing would know
     * which URL the current markup pointed at.
     */
    public function test_opening_a_document_twice_does_not_store_its_pictures_twice(): void
    {
        $owner = $this->staff();
        $file = $this->wordFileWithPicture($owner);

        $first = $this->editor()->read($file, EditorFormat::Html, $owner);
        $second = $this->editor()->read($file, EditorFormat::Html, $owner);

        $this->assertSame(1, FileEditorImage::query()->where('file_id', $file->id)->count());
        $this->assertSame($first, $second);
    }

    /**
     * And it survives the save: the picture goes back into the `.docx`.
     *
     * A round trip through the whole path — read, store, commit, read again —
     * because the two halves are separate translations and either one being
     * wrong loses the picture silently. The second read finding the *same*
     * row is what says the bytes that came back are the bytes that went in.
     */
    public function test_a_picture_survives_being_saved_as_a_version(): void
    {
        $owner = $this->staff();
        $file = $this->wordFileWithPicture($owner);

        $body = $this->editor()->read($file, EditorFormat::Html, $owner);

        $updated = $this->editor()->commit($owner, $file, EditorFormat::Html, $body.'<p>And more.</p>');

        $this->assertSame(2, $updated->versionNumber());

        $after = $this->editor()->read($updated->refresh(), EditorFormat::Html, $owner);

        $this->assertStringContainsString('And more.', $after);
        $this->assertStringContainsString('/files/editor/image/', $after);
        $this->assertSame(1, FileEditorImage::query()->where('file_id', $file->id)->count());
    }

    /**
     * A picture large enough to matter still saves, and that is a regression.
     *
     * **A `data:` URI is megabytes, and a regex over one backtracks.** The
     * seam that closes void elements for XML used a lazy `[^>]*?` followed by
     * an optional slash, which backtracks across the whole attribute list —
     * so on exactly the documents holding a picture it passed PCRE's default
     * `backtrack_limit`, `preg_replace` returned **null**, and the cast around
     * it handed the writer an empty string. The guard in `toDocx()` caught the
     * empty document, which is why this surfaced as *"These edits could not be
     * written as a Word document"* rather than as a wiped file — the right
     * failure, for the wrong reason, on every save of a real photograph.
     *
     * The fixture has to be genuinely large: the small one beside it is some
     * 50 KB encoded and sails under the limit, which is why every picture test
     * here passed while no real picture could be saved at all.
     */
    public function test_a_picture_too_large_for_one_regex_still_saves(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile(
            $owner,
            '<p>Before</p><p><img src="data:image/png;base64,'
                .base64_encode($this->pngBytes(700)).'"></p>',
        );

        $body = $this->editor()->read($file, EditorFormat::Html, $owner);

        $this->assertGreaterThan(
            (int) ini_get('pcre.backtrack_limit'),
            strlen($this->editorMarkupAsWritten($file, $body)),
            'the fixture must be past the limit, or this test asserts nothing',
        );

        $updated = $this->editor()->commit($owner, $file, EditorFormat::Html, $body.'<p>Saved.</p>');

        $this->assertSame(2, $updated->versionNumber());

        $after = $this->editor()->read($updated->refresh(), EditorFormat::Html, $owner);

        $this->assertStringContainsString('Saved.', $after);
        $this->assertStringContainsString('/files/editor/image/', $after);
    }

    /** The markup as the converter sees it: every picture back as its bytes. */
    private function editorMarkupAsWritten(File $file, string $body): string
    {
        $externalise = new \ReflectionMethod($this->editor(), 'externalise');

        return (string) $externalise->invoke($this->editor(), $file, $body);
    }

    // ---------------------------------------------------------------- workbooks

    /**
     * A real `.xlsx` on the disk, written by the converter itself.
     *
     * @param  array<string, mixed>|null  $grid
     */
    private function workbookFile(User $owner, ?array $grid = null): File
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';

        app(SpreadsheetConverter::class)->toXlsx($grid ?? $this->sampleGrid(), $path);

        $file = app(FileStorage::class)->store(
            new UploadedFile(
                $path,
                'budget.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true,
            ),
            $this->root($owner),
            $owner,
        );

        @unlink($path);

        return $file;
    }

    /** @return array<string, mixed> */
    private function sampleGrid(): array
    {
        return ['sheets' => [[
            'name' => 'Budget',
            'rows' => 20,
            'columns' => 6,
            'cells' => [
                'A1' => ['v' => 'Item', 's' => ['b' => true, 'bg' => '#fef3c7', 'a' => 'center', 'border' => true]],
                'B1' => ['v' => 'Cost', 's' => ['b' => true]],
                'A2' => ['v' => 'Paper'],
                'B2' => ['v' => 1250.5, 's' => ['nf' => 'peso']],
                'A3' => ['v' => 'Ink'],
                'B3' => ['v' => 800, 's' => ['nf' => 'peso']],
                'A4' => ['v' => 'Total', 's' => ['b' => true, 'ff' => 'Georgia', 'fs' => 14, 'c' => '#07559e']],
                'B4' => ['f' => '=SUM(B2:B3)'],
                'C1' => ['v' => '2026-12-09', 's' => ['nf' => 'date']],
            ],
            'widths' => [0 => 180],
            'merges' => ['E1:F1'],
            'frozen' => true,
        ]], 'active' => 0];
    }

    /** @return array<string, mixed> */
    private function gridOf(File $file, User $owner): array
    {
        return json_decode($this->editor()->read($file, EditorFormat::Sheet, $owner), true);
    }

    /**
     * A workbook opens as a grid, and the grid is the whole of what it holds.
     *
     * The assertions are the four kinds of thing a cell can be — a label, a
     * number with a format, a formula with its last answer, and a date read
     * out as text rather than as the serial number the file stores. A date is
     * the one worth stating: the serial is the honest representation of the
     * file and a hopeless one to type, so the editor carries `2026-12-09` and
     * the format code in the file is what makes it a date in both directions.
     */
    public function test_a_workbook_opens_as_a_grid(): void
    {
        $owner = $this->staff();
        $file = $this->workbookFile($owner);

        $grid = $this->gridOf($file, $owner);
        $cells = $grid['sheets'][0]['cells'];

        $this->assertSame('Budget', $grid['sheets'][0]['name']);
        $this->assertSame('Item', $cells['A1']['v']);
        $this->assertTrue($cells['A1']['s']['b']);
        $this->assertSame('#fef3c7', $cells['A1']['s']['bg']);
        $this->assertSame('peso', $cells['B2']['s']['nf']);
        $this->assertSame(1250.5, $cells['B2']['v']);
        $this->assertSame('=SUM(B2:B3)', $cells['B4']['f']);
        $this->assertSame('2026-12-09', $cells['C1']['v']);
        $this->assertSame(['E1:F1'], $grid['sheets'][0]['merges']);
        $this->assertTrue($grid['sheets'][0]['frozen']);

        /*
         * And the page gets it as a grid, with the vocabulary the toolbar is
         * built from — sent from the one place it is decided, so a control
         * cannot offer a format the gate drops.
         */
        $page = $this->actingAs($owner)
            ->get(route('files.editor', $file->public_id))
            ->assertOk()
            ->viewData('page');

        $this->assertSame('sheet', $page['props']['format']);
        $this->assertSame('Workbook', $page['props']['format_label']);
        $this->assertFalse($page['props']['is_exact']);
        $this->assertSame(array_keys(EditorGrid::NUMBER_FORMATS), $page['props']['grid']['formats']);
        $this->assertSame('Budget', json_decode($page['props']['body'], true)['sheets'][0]['name']);
    }

    /**
     * And it survives the save, which is the property the subset exists for.
     *
     * Every value asserted here was chosen the same way the Word toolbar's
     * was: the converter has to write it **and** read it back out of the
     * workbook it just wrote. A property that fails that is formatting
     * somebody applies, autosaves, and silently loses.
     */
    public function test_a_workbook_survives_being_saved_as_a_version(): void
    {
        $owner = $this->staff();
        $file = $this->workbookFile($owner);

        $grid = $this->gridOf($file, $owner);
        $grid['sheets'][0]['cells']['A5'] = ['v' => 'Toner', 's' => ['i' => true, 'a' => 'right']];
        $grid['sheets'][0]['cells']['B5'] = ['v' => 95.25, 's' => ['nf' => 'number']];

        $updated = $this->editor()->commit($owner, $file, EditorFormat::Sheet, json_encode($grid));

        $this->assertSame(2, $updated->versionNumber());

        $after = $this->gridOf($updated->refresh(), $owner);
        $cells = $after['sheets'][0]['cells'];

        $this->assertSame('Toner', $cells['A5']['v']);
        $this->assertTrue($cells['A5']['s']['i']);
        $this->assertSame('right', $cells['A5']['s']['a']);
        $this->assertSame(95.25, $cells['B5']['v']);
        $this->assertSame('number', $cells['B5']['s']['nf']);
        $this->assertSame('=SUM(B2:B3)', $cells['B4']['f']);
        $this->assertSame('Georgia', $cells['A4']['s']['ff']);
        $this->assertSame(14, $cells['A4']['s']['fs']);
        $this->assertSame('#07559e', $cells['A4']['s']['c']);
    }

    /**
     * A formula is answered by the server, on the way back from the autosave.
     *
     * The one evaluator, and the reason there is only one: a second
     * implementation in the browser would disagree with the library that
     * writes the file the moment either is extended, and would disagree
     * silently, because a number looks like a number.
     */
    public function test_the_autosave_answers_the_formulas(): void
    {
        $owner = $this->staff();
        $file = $this->workbookFile($owner);

        $grid = $this->gridOf($file, $owner);
        $grid['sheets'][0]['cells']['B5'] = ['f' => '=B4*2'];

        $response = $this->actingAs($owner)->postJson(route('files.editor.draft'), [
            'public_id' => $file->public_id,
            'format' => 'sheet',
            'body' => json_encode($grid),
        ])->assertOk();

        $this->assertSame(2050.5, $response->json('values.Budget.B4'));
        $this->assertEquals(4101, $response->json('values.Budget.B5'));
    }

    /**
     * A cell holding the literal text `=rate` is a note, not a formula.
     *
     * The file distinguishes the two — a formula has its own data type — and
     * reading the leading character instead would turn somebody's note into a
     * formula that then fails to evaluate, so the note becomes `#NAME?` on
     * the next calculation.
     */
    public function test_text_that_looks_like_a_formula_stays_text(): void
    {
        $owner = $this->staff();
        $file = $this->workbookFile($owner, ['sheets' => [[
            'name' => 'Notes',
            'rows' => 5,
            'columns' => 3,
            'cells' => ['A1' => ['v' => '=rate x hours'], 'A2' => ['f' => '=1+1']],
        ]], 'active' => 0]);

        $cells = $this->gridOf($file, $owner)['sheets'][0]['cells'];

        $this->assertSame('=rate x hours', $cells['A1']['v']);
        $this->assertArrayNotHasKey('f', $cells['A1']);
        $this->assertSame('=1+1', $cells['A2']['f']);
    }

    /**
     * What the subset cannot carry is refused where it enters, not after a
     * save.
     *
     * `EditorGrid` is the gate, and it closes every enumeration: a typeface
     * the converter cannot write, a number format this application cannot
     * name, an alignment nobody offered. Each of those would otherwise be a
     * value written into the column, drawn on screen, and gone from the file
     * the next time it was opened.
     */
    public function test_formatting_the_round_trip_cannot_keep_is_refused_at_the_grid(): void
    {
        $grid = EditorGrid::sanitize(['sheets' => [[
            'name' => 'Sheet1',
            'cells' => ['A1' => ['v' => 'x', 's' => [
                'ff' => 'Comic Sans MS',
                'fs' => 13,
                'nf' => 'scientific',
                'a' => 'justify',
                'c' => 'rebeccapurple',
                'rot' => 45,
            ]]],
        ]]]);

        $style = $grid['sheets'][0]['cells']['A1']['s'] ?? [];

        $this->assertSame([], $style, 'nothing in that style is in the subset');
    }

    /**
     * A cell outside the sheet's declared extent is dropped, and the grid
     * that is drawn is therefore not the grid that is kept.
     *
     * This is the rule `SheetEditor::cover()` is written against, and it is
     * pinned here because it is silent: the server does not refuse such a
     * draft, it cleans it — so a client that lets somebody type into a cell
     * past `rows` or `columns` without raising the extent to take it in
     * loses that cell at the next autosave, with nothing said on either
     * side. The grid draws a runway of blank rows and columns ahead of the
     * scroll, which is a *view*; `cover()` is what turns a write into the
     * document actually getting bigger.
     *
     * The bound itself is right and is not what is being questioned — a
     * sheet states its own size, and a cell outside it is malformed input.
     * What this holds is that the two halves agree about where the edge is.
     */
    public function test_a_cell_outside_the_declared_extent_is_dropped(): void
    {
        $grid = EditorGrid::sanitize(['sheets' => [[
            'name' => 'Sheet1',
            'rows' => 4,
            'columns' => 3,
            'cells' => [
                'A1' => ['v' => 'kept'],
                'C4' => ['v' => 'kept, the far corner'],
                'D4' => ['v' => 'one column too far'],
                'A5' => ['v' => 'one row too far'],
            ],
        ]]]);

        $cells = $grid['sheets'][0]['cells'];

        $this->assertArrayHasKey('A1', $cells);
        $this->assertArrayHasKey('C4', $cells);
        $this->assertArrayNotHasKey('D4', $cells, 'a column past the extent is not kept');
        $this->assertArrayNotHasKey('A5', $cells, 'a row past the extent is not kept');
    }

    /**
     * Raising the extent is all it takes to keep the same cell, which is the
     * other half of the rule above and the whole of what `cover()` does.
     */
    public function test_raising_the_extent_keeps_the_cell_that_was_dropped(): void
    {
        $grid = EditorGrid::sanitize(['sheets' => [[
            'name' => 'Sheet1',
            'rows' => 5,
            'columns' => 4,
            'cells' => [
                'D4' => ['v' => 'one column too far'],
                'A5' => ['v' => 'one row too far'],
            ],
        ]]]);

        $cells = $grid['sheets'][0]['cells'];

        $this->assertArrayHasKey('D4', $cells);
        $this->assertArrayHasKey('A5', $cells);
    }

    /**
     * Two sheets of one name is a workbook Excel refuses outright.
     *
     * Enforced where the draft is cleaned rather than left to the writer, or
     * the refusal would arrive at the save, having been on screen for an hour.
     */
    public function test_two_sheets_cannot_share_a_name(): void
    {
        $grid = EditorGrid::sanitize(['sheets' => [
            ['name' => 'Summary'],
            ['name' => 'Summary'],
            ['name' => '  Sum/mary:  '],
        ]]);

        $names = array_column($grid['sheets'], 'name');

        $this->assertSame(['Summary', 'Summary (2)', 'Sum mary'], $names);
    }

    /**
     * A workbook larger than the editor can hold whole is refused, and the
     * refusal is a sentence rather than a crash page.
     *
     * The editor holds the whole document and a commit writes the whole
     * document back, so a workbook it could only partly load would be cut
     * down by its own save — the same rule `MAX_BYTES` states, applied to the
     * one dimension a byte count does not describe.
     */
    public function test_a_workbook_too_large_to_hold_whole_is_refused(): void
    {
        $owner = $this->staff();
        $cells = [];

        for ($row = 1; $row <= EditorGrid::MAX_ROWS + 5; $row++) {
            $cells['A'.$row] = ['v' => $row];
        }

        $path = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';

        // Written past the bound deliberately, which means going round
        // `EditorGrid` — it is the gate, so a grid that came through it could
        // never be this big.
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();

        foreach ($cells as $address => $cell) {
            $sheet->setCellValue($address, $cell['v']);
        }

        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        $file = app(FileStorage::class)->store(
            new UploadedFile($path, 'big.xlsx', null, null, true),
            $this->root($owner),
            $owner,
        );

        @unlink($path);

        $page = $this->actingAs($owner)
            ->get(route('files.editor', $file->public_id))
            ->assertOk()
            ->viewData('page');

        $this->assertFalse($page['props']['can']['save']);
        $this->assertSame('', $page['props']['body']);
        $this->assertStringContainsString('larger than this editor can hold whole', (string) $page['props']['refusal']);
    }

    /**
     * A stamped workbook is edited without this application's cover sheet,
     * and the commit draws a fresh one.
     *
     * The same arrangement as a Word document's cover page and for the same
     * reason: the sheet carrying the tracking code is our mark rather than
     * the author's content, so showing it as an editable tab would invite
     * somebody to retype or delete a code printed on a folder.
     *
     * Where it differs is the strip. A Word stamp is a block *inside* the
     * document and has to be lifted out of the bytes; a workbook's is a sheet
     * of its own, and the editor re-writes the whole workbook — so there is
     * nothing to lift, only a sheet to leave out of the grid.
     */
    public function test_a_stamped_workbook_is_edited_without_its_cover_sheet(): void
    {
        $owner = $this->staff();
        $file = $this->workbookFile($owner);
        $document = $this->trackedDocument($owner, $file);

        app(DocumentRegistrar::class)->stampFile($document, $file->refresh());

        $file->refresh();

        $this->assertSame(DocumentStamp::Xlsx, $file->stamp);
        $this->assertTrue($this->editor()->mayEdit($owner, $file));

        $grid = $this->gridOf($file, $owner);
        $names = array_column($grid['sheets'], 'name');

        $this->assertNotContains(ExcelCoverSheet::SHEET_NAME, $names);
        $this->assertContains('Budget', $names);
        $this->assertStringNotContainsString($document->code, json_encode($grid));

        $this->actingAs($owner)->post(route('files.editor.commit'), [
            'public_id' => $file->public_id,
            'format' => 'sheet',
            'body' => json_encode($grid),
        ])->assertRedirect();

        $file->refresh();

        $this->assertSame(2, $file->versionNumber());
        $this->assertSame(DocumentStamp::Xlsx, $file->stamp, 'the new version carries a freshly drawn cover sheet');

        // And the editor opens the new version without it, once — a second
        // pass is what would show whether the strip and the redraw agree.
        $again = $this->gridOf($file, $owner);

        $this->assertSame(['Budget'], array_column($again['sheets'], 'name'));
    }

    /**
     * An unstamped workbook stays unstamped.
     *
     * An edit is not the moment to start marking a file nobody asked to have
     * marked, which is what `$wanted` carries through the restamp.
     */
    public function test_an_unstamped_workbook_stays_unstamped_after_an_edit(): void
    {
        $owner = $this->staff();
        $file = $this->workbookFile($owner);

        $this->trackedDocument($owner, $file);

        $this->assertSame(DocumentStamp::None, $file->stamp);

        $this->actingAs($owner)->post(route('files.editor.commit'), [
            'public_id' => $file->public_id,
            'format' => 'sheet',
            'body' => json_encode($this->gridOf($file, $owner)),
        ])->assertRedirect();

        $this->assertSame(DocumentStamp::None, $file->refresh()->stamp);
    }

    /**
     * A picture is served to whoever may read the file, and to nobody else.
     *
     * Resolved against the **file**, never against the image: a second
     * authorization subject would be a second, quieter door to one document's
     * contents. 404 rather than 403, so "not yours" and "no such image" stay
     * indistinguishable.
     */
    public function test_a_picture_is_served_through_the_files_own_rule(): void
    {
        $owner = $this->staff();
        $stranger = $this->staff('2002');
        $file = $this->wordFileWithPicture($owner);

        $this->editor()->read($file, EditorFormat::Html, $owner);
        $image = FileEditorImage::query()->where('file_id', $file->id)->sole();

        $this->actingAs($owner)->get(route('files.editor.image', ['image' => $image->public_id]))->assertOk();
        $this->actingAs($stranger)->get(route('files.editor.image', ['image' => $image->public_id]))->assertNotFound();
    }

    /** Placing a picture is editing, so somebody who may not edit may not place one. */
    public function test_only_somebody_who_may_edit_may_place_a_picture(): void
    {
        $owner = $this->staff();
        $stranger = $this->staff('2002');
        $file = $this->wordFile($owner);

        $this->actingAs($stranger)->post(route('files.editor.image.store'), [
            'public_id' => $file->public_id,
            'image' => UploadedFile::fake()->createWithContent('logo.png', $this->pngBytes()),
        ])->assertNotFound();

        $this->assertSame(0, FileEditorImage::query()->count());
    }

    /**
     * Only a format the writer can carry.
     *
     * PHPWord embeds JPEG, GIF and PNG and nothing else, so a WebP admitted
     * here would upload cleanly, show in the draft, and then refuse the whole
     * document at the commit — an afternoon's work lost to a picture. A
     * refusal now is a sentence.
     */
    public function test_a_format_the_writer_cannot_carry_is_refused_at_the_upload(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner);

        $this->actingAs($owner)->post(route('files.editor.image.store'), [
            'public_id' => $file->public_id,
            'image' => UploadedFile::fake()->createWithContent('diagram.webp', 'RIFF????WEBPVP8 '),
        ])->assertSessionHasErrors('image');

        $this->actingAs($owner)->postJson(route('files.editor.image.store'), [
            'public_id' => $file->public_id,
            'image' => UploadedFile::fake()->createWithContent('logo.png', $this->pngBytes()),
        ])->assertOk()->assertJsonStructure(['url']);
    }

    /**
     * The markup may name one of our pictures and nothing else.
     *
     * Each refusal is its own reason. A `data:` URI is the payload the column
     * must not hold. An external URL reports every reader of a confidential
     * document to whoever owns that host, and breaks the day they take the
     * picture down. `javascript:` is the ordinary reason a sanitiser exists.
     */
    public function test_the_sanitiser_keeps_only_our_own_pictures(): void
    {
        $kept = EditorHtml::sanitize('<p><img src="/files/editor/image/'.str_repeat('a', 26).'"></p>');

        $this->assertStringContainsString('<img src="/files/editor/image/', $kept);

        foreach ([
            'data:image/png;base64,iVBORw0KGgo=',
            'https://evil.example/pixel.png',
            'javascript:alert(1)',
            '/files/editor/image/../../etc/passwd',
            '/files/editor/image/short',
        ] as $refused) {
            $this->assertStringNotContainsString(
                '<img',
                EditorHtml::sanitize('<p><img src="'.$refused.'"></p>'),
                "a picture at {$refused} must not survive the sanitiser",
            );
        }
    }

    /**
     * A picture belonging to another document is not pulled into this one.
     *
     * The markup arrives from a request, so a `public_id` in it is something
     * a person could have typed. Without the `file_id` clause on the way out,
     * a URL naming somebody else's picture would be fetched and written into
     * this document — a copy of a confidential scan obtained by editing a
     * file you own.
     */
    public function test_a_picture_from_another_document_is_not_written_into_this_one(): void
    {
        $owner = $this->staff();
        $other = $this->staff('2002');

        $theirs = $this->wordFileWithPicture($other);
        $this->editor()->read($theirs, EditorFormat::Html, $other);
        $image = FileEditorImage::query()->where('file_id', $theirs->id)->sole();

        $mine = $this->wordFile($owner);

        $updated = $this->editor()->commit(
            $owner,
            $mine,
            EditorFormat::Html,
            '<p>Mine</p><p><img src="/files/editor/image/'.$image->public_id.'"></p>',
        );

        // The `<img>` could not be resolved against this file, so it was
        // removed before the writer saw it: the document saves, minus a
        // picture that was never this document's.
        $after = $this->editor()->read($updated->refresh(), EditorFormat::Html, $owner);

        $this->assertStringContainsString('Mine', $after);
        $this->assertStringNotContainsString('<img', $after);
    }

    /**
     * A line break does not empty the document, which it did.
     *
     * `Html::addHtml()` parses its fragment with `loadXML`, so `<br>` — what
     * `DOMDocument::saveHTML()` writes, because it is void in HTML — is a tag
     * mismatch in XML. libxml abandoned the parse, PHPWord added **nothing**,
     * and `addHtml()` returned without raising anything this application could
     * catch: the commit succeeded and wrote a valid, perfectly empty `.docx`
     * over somebody's document. One line break anywhere was enough, and the
     * editor's whole test corpus happened not to contain one.
     */
    public function test_a_line_break_does_not_empty_the_saved_document(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner, '<p>Only this</p>');

        $updated = $this->editor()->commit(
            $owner,
            $file,
            EditorFormat::Html,
            '<p>First line<br>second line</p><p>Second paragraph</p>',
        );

        $after = $this->editor()->read($updated->refresh(), EditorFormat::Html, $owner);

        $this->assertStringContainsString('First line', $after);
        $this->assertStringContainsString('second line', $after);
        $this->assertStringContainsString('Second paragraph', $after);
    }

    /**
     * A picture's size survives the round trip, in pixels.
     *
     * PHPWord's own Word2007 reader keeps no geometry at all, which is why
     * `WordDocumentConverter` parses `word/document.xml` directly — so this
     * asserts the property that parsing exists for: what the editor sent back
     * is what the editor is handed next time. The picture is deliberately
     * sized to something neither its natural size nor the page width, because
     * either would pass against a converter that had simply forgotten.
     */
    public function test_a_pictures_size_survives_being_saved_as_a_version(): void
    {
        $owner = $this->staff();
        $file = $this->wordFileWithPicture($owner);

        $body = $this->editor()->read($file, EditorFormat::Html, $owner);
        // The width and height the reader is handed are *replaced*, not
        // appended to: a tag carrying two `width` attributes is parsed as
        // carrying the first, so appending would assert nothing.
        $sized = preg_replace('#\s*(width|height)="\d+"#', '', $body);
        $sized = preg_replace('#<img ([^>]*?)/?>#', '<img $1 width="280" height="140">', $sized, 1);

        $updated = $this->editor()->commit($owner, $file, EditorFormat::Html, $sized);
        $after = $this->editor()->read($updated->refresh(), EditorFormat::Html, $owner);

        $this->assertMatchesRegularExpression('#<img[^>]*\bwidth="28[0-9]"#', $after);
        $this->assertMatchesRegularExpression('#<img[^>]*\bheight="1[34][0-9]"#', $after);
    }

    /**
     * A picture nobody sized is written to fit the page, not to its own
     * pixel count.
     *
     * **This was a screenshot 26 inches wide.** PHPWord writes a picture with
     * no explicit size at its natural pixel count and emits that as *points*,
     * so a 1,919px screenshot became a picture far wider than any page —
     * hanging off the edge in Word, drawn outside the page by the browser's
     * renderer, and so reading as a save that had lost the picture. It looked
     * right on the writing surface the whole time, because a canvas is CSS
     * and CSS has `max-width`; a Word document has no such thing.
     *
     * The ceiling is the text column the editor draws, and it is a ceiling:
     * the picture below it keeps the size it was given, ratio intact.
     */
    public function test_a_picture_is_written_no_wider_than_the_page(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile(
            $owner,
            '<p><img src="data:image/png;base64,'.base64_encode($this->pngBytes(900)).'"></p>',
        );

        $body = $this->editor()->read($file, EditorFormat::Html, $owner);
        $updated = $this->editor()->commit($owner, $file, EditorFormat::Html, $body);
        $after = $this->editor()->read($updated->refresh(), EditorFormat::Html, $owner);

        preg_match('#<img[^>]*\bwidth="(\d+)"[^>]*\bheight="(\d+)"#', $after, $size);

        $this->assertNotEmpty($size, 'the picture must come back carrying a size');
        $this->assertSame(624, (int) $size[1]);
        $this->assertSame(624, (int) $size[2], 'a square picture stays square');
    }

    /**
     * Each of the four layouts comes back as itself.
     *
     * `inline` is the **absence** of `data-wrap`, not a value of it, and that
     * is the case most worth asserting: PHPWord writes `<w10:wrap
     * type="inline"/>` on every picture it draws, so a reader that treated
     * the element's presence as "this floats" reported every ordinary picture
     * as floating — which is exactly what it did before this test existed.
     */
    public function test_each_picture_layout_comes_back_as_itself(): void
    {
        $owner = $this->staff();

        foreach (['inline', 'square', 'behind', 'front'] as $wrap) {
            $file = $this->wordFileWithPicture($owner);

            $body = $this->editor()->read($file, EditorFormat::Html, $owner);
            $laid = $wrap === 'inline'
                ? $body
                : preg_replace('#<img ([^>]*)>#', '<img $1 data-wrap="'.$wrap.'">', $body, 1);

            $updated = $this->editor()->commit($owner, $file, EditorFormat::Html, $laid);
            $after = $this->editor()->read($updated->refresh(), EditorFormat::Html, $owner);

            if ($wrap === 'inline') {
                $this->assertStringNotContainsString('data-wrap', $after, 'inline must not be stated');

                continue;
            }

            $this->assertStringContainsString('data-wrap="'.$wrap.'"', $after, $wrap.' did not survive');
        }
    }

    /**
     * A layout the markup does not name is not invented, and one it names
     * wrongly is dropped.
     *
     * `EditorHtml` is the gate: `data-wrap` is an allowlisted attribute with
     * an allowlisted *value*, because the converter matches on the word and a
     * word it does not know would fall through to a default — silently
     * laying a picture out some way nobody chose.
     */
    public function test_an_unknown_picture_layout_is_dropped(): void
    {
        $owner = $this->staff();
        $file = $this->wordFileWithPicture($owner);

        $body = $this->editor()->read($file, EditorFormat::Html, $owner);
        $cleaned = EditorHtml::sanitize(
            preg_replace('#<img ([^>]*)>#', '<img $1 data-wrap="diagonal" width="9999">', $body, 1)
        );

        $this->assertStringNotContainsString('diagonal', $cleaned);
        $this->assertStringNotContainsString('9999', $cleaned);
        $this->assertStringContainsString('/files/editor/image/', $cleaned);
    }

    /**
     * An ampersand does not empty the document, and this one was live.
     *
     * PHPWord interpolates a run's text straight into `word/document.xml`
     * unless output escaping is on, and it is off by default — so a single
     * `&`, `<` or `>` produced a main part that was not well-formed XML. Word
     * reports unreadable content and reading it back here yields *nothing*,
     * which is precisely the failure that was reported: the save said it had
     * worked and the next open showed an empty document. "Finance & Admin"
     * was enough.
     */
    public function test_an_ampersand_does_not_empty_the_saved_document(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner, '<p>Before</p>');

        $updated = $this->editor()->commit(
            $owner,
            $file,
            EditorFormat::Html,
            '<p>Finance &amp; Admin</p><p>5 &lt; 7 and 9 &gt; 3</p>',
        );

        $after = $this->editor()->read($updated->refresh(), EditorFormat::Html, $owner);

        $this->assertStringContainsString('Finance &amp; Admin', $after);
        $this->assertStringContainsString('5 &lt; 7 and 9 &gt; 3', $after);
    }

    /**
     * And it stays that way, which is the other half of the same defect.
     *
     * PHPWord's reader hands back the raw characters of `<w:t>`, so a
     * correctly escaped document comes back with `&amp;` as four characters
     * unless something decodes it. Left alone the round trip *grows*: one
     * save renders `&` as `&amp;` on screen, the next as `&amp;amp;`. Three
     * passes, because a single round trip cannot tell a stable answer from
     * one that has only escaped once.
     */
    public function test_an_ampersand_does_not_grow_with_each_version(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner, '<p>Before</p>');
        $body = '<p>R&amp;D &amp; Finance</p>';

        for ($pass = 0; $pass < 3; $pass++) {
            $file = $this->editor()->commit($owner, $file, EditorFormat::Html, $body)->refresh();
            $body = $this->editor()->read($file, EditorFormat::Html, $owner);

            $this->assertStringContainsString('R&amp;D &amp; Finance', $body, 'pass '.$pass);
            $this->assertStringNotContainsString('&amp;amp;', $body, 'pass '.$pass);
        }
    }

    /**
     * Typeface, size, colour, superscript and subscript all survive a save.
     *
     * Each of them is in the toolbar because it passed this test and for no
     * other reason: PHPWord has to be able to write it from the markup *and*
     * read it back out of the document it wrote. Two passes, because a
     * property that merely escapes once would pass a single round trip.
     */
    public function test_typography_survives_being_saved_as_a_version(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner, '<p>Before</p>');

        $body = '<p><span style="font-family: Georgia; font-size: 18pt; color: #c0392b">Set apart</span></p>'
            .'<p>H<sub>2</sub>O at 10<sup>-3</sup></p>';

        for ($pass = 0; $pass < 2; $pass++) {
            $file = $this->editor()->commit($owner, $file, EditorFormat::Html, $body)->refresh();
            $body = $this->editor()->read($file, EditorFormat::Html, $owner);

            $this->assertStringContainsString('font-family: Georgia', $body, 'pass '.$pass);
            $this->assertStringContainsString('font-size: 18pt', $body, 'pass '.$pass);
            $this->assertStringContainsString('color: #c0392b', $body, 'pass '.$pass);
            $this->assertStringContainsString('<sub>2</sub>', $body, 'pass '.$pass);
            $this->assertStringContainsString('<sup>-3</sup>', $body, 'pass '.$pass);
        }
    }

    /**
     * And what the round trip cannot keep is refused where it enters, not
     * lost after a save.
     *
     * Highlighting and line height are both *written* by PHPWord and both
     * lost by its reader; indentation is not even written. A toolbar button
     * for any of them would be formatting somebody applies, autosaves and
     * finds gone — so they are dropped by the sanitiser, which is the one
     * place that decision can be made once. The difference matters to the
     * reader: nothing is ever shown that will not be there next time.
     */
    public function test_formatting_the_round_trip_cannot_keep_is_refused_at_the_gate(): void
    {
        $cleaned = EditorHtml::sanitize(
            '<p style="margin-left: 48px; line-height: 2">'
            .'<span style="background-color: #ffff00; letter-spacing: 2px; font-size: 12pt">Flagged</span>'
            .'</p>'
        );

        $this->assertStringContainsString('font-size: 12pt', $cleaned);
        $this->assertStringNotContainsString('background-color', $cleaned);
        $this->assertStringNotContainsString('letter-spacing', $cleaned);
        $this->assertStringNotContainsString('line-height', $cleaned);
        $this->assertStringNotContainsString('margin-left', $cleaned);
    }

    /**
     * A typeface nobody can resolve is not carried, and the spelling is the
     * list's own.
     *
     * A font name is a reference to software on the machine that opens the
     * document: one that is not there is substituted silently, so a document
     * set in something exotic looks different to every reader. `<font face>`
     * is read as well as the style, because that is what some browsers still
     * emit for the same command.
     */
    public function test_only_a_typeface_from_the_list_is_carried(): void
    {
        $this->assertStringContainsString(
            'font-family: Times New Roman',
            EditorHtml::sanitize('<p><span style="font-family: &quot;times new roman&quot;, serif">x</span></p>')
        );

        $this->assertStringContainsString(
            'font-family: Verdana',
            EditorHtml::sanitize('<p><font face="Verdana">x</font></p>')
        );

        $bespoke = EditorHtml::sanitize('<p><span style="font-family: Comic Sans MS">x</span></p>');

        $this->assertStringNotContainsString('font-family', $bespoke);
        $this->assertStringNotContainsString('<span', $bespoke);
    }

    /**
     * A colour is six hex digits however it arrived, and a size is whole
     * points.
     *
     * Browsers write `rgb()` for a colour they chose themselves and `px` for
     * a size, so refusing those spellings would drop the value on exactly the
     * browsers that set it. Both are bounded, because a `.docx` carrying a
     * 900pt run is a document Word will not lay out.
     */
    public function test_a_colour_and_a_size_are_normalised_or_dropped(): void
    {
        $this->assertStringContainsString(
            'color: #00aeef',
            EditorHtml::sanitize('<p><span style="color: rgb(0, 174, 239)">x</span></p>')
        );

        $this->assertStringContainsString(
            'font-size: 12pt',
            EditorHtml::sanitize('<p><span style="font-size: 16px">x</span></p>')
        );

        $this->assertStringNotContainsString(
            'font-size',
            EditorHtml::sanitize('<p><span style="font-size: 900pt">x</span></p>')
        );

        $this->assertStringNotContainsString(
            'color',
            EditorHtml::sanitize('<p><span style="color: var(--brand)">x</span></p>')
        );
    }

    /**
     * An unsaved edit holds the rest of the application on its own page.
     *
     * The editor's own guards cover a click, an Inertia visit and the Back
     * button, and none of them can see a typed address, a bookmark or a
     * second tab. A guard that holds for most ways out is the worst kind,
     * because somebody learns to trust it — so the rule is stated once more
     * where it cannot be stepped around, and the page's guards become the
     * courteous version that answers without a round trip.
     */
    public function test_an_unsaved_edit_holds_the_rest_of_the_application(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner, '<p>Before.</p>');

        $this->actingAs($owner)->get(route('files.editor', $file->public_id))->assertOk();

        $this->actingAs($owner)->post(route('files.editor.draft'), [
            'public_id' => $file->public_id,
            'format' => 'html',
            'body' => '<p>Half a sentence</p>',
        ])->assertOk();

        $this->actingAs($owner)
            ->withHeader('Sec-Fetch-Mode', 'navigate')
            ->get('/dashboard')
            ->assertRedirect(route('files.editor', ['file' => $file->public_id, 'unsaved' => 1]));
    }

    /**
     * And it holds nothing once the work is saved or thrown away.
     *
     * Checked against the draft row rather than trusted from the session, so
     * a commit, a discard, and anything else that clears the row all end the
     * hold without having to remember to.
     */
    public function test_the_hold_ends_with_the_draft(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner, '<p>Before.</p>');

        $this->actingAs($owner)->get(route('files.editor', $file->public_id))->assertOk();
        $this->actingAs($owner)->post(route('files.editor.draft'), [
            'public_id' => $file->public_id,
            'format' => 'html',
            'body' => '<p>Half a sentence</p>',
        ])->assertOk();

        $this->actingAs($owner)->delete(route('files.editor.discard'), [
            'public_id' => $file->public_id,
        ])->assertOk();

        $this->actingAs($owner)
            ->withHeader('Sec-Fetch-Mode', 'navigate')
            ->get('/dashboard')
            ->assertOk();
    }

    /**
     * Releasing the hold is the session half of leaving, and it is only that.
     *
     * The dialog's two answers both end the hold — saving the version, or
     * leaving without saving, which discards first and then releases — and
     * this endpoint is the second half of the second one. It deliberately
     * does not touch the draft row: discarding is the discard endpoint's job,
     * and an endpoint that quietly did the other's work would be a second
     * way to throw somebody's typing away.
     *
     * The hold would end on its own at the next navigation once the draft is
     * gone, since the middleware asks the row rather than trusting the
     * session. Clearing the key here is what makes leaving immediate rather
     * than one redirect later.
     */
    public function test_releasing_the_hold_is_the_session_half_of_leaving(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner, '<p>Before.</p>');

        $this->actingAs($owner)->get(route('files.editor', $file->public_id))->assertOk();
        $this->actingAs($owner)->post(route('files.editor.draft'), [
            'public_id' => $file->public_id,
            'format' => 'html',
            'body' => '<p>Half a sentence</p>',
        ])->assertOk();

        $this->actingAs($owner)->post(route('files.editor.release'))->assertOk();

        $this->actingAs($owner)
            ->withHeader('Sec-Fetch-Mode', 'navigate')
            ->get('/dashboard')
            ->assertOk();

        $this->assertDatabaseHas('file_edit_drafts', [
            'file_id' => $file->id,
            'user_id' => $owner->id,
        ]);
    }

    /**
     * It holds a *navigation*, and nothing else.
     *
     * An image, a download, a stream and the autosave itself are not
     * navigations, and redirecting any of them would break the editor rather
     * than guard it — the editor's own pictures are served by a GET while
     * the hold is in force.
     */
    public function test_the_hold_does_not_touch_anything_but_a_navigation(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner, '<p>Before.</p>');

        $this->actingAs($owner)->get(route('files.editor', $file->public_id))->assertOk();
        $this->actingAs($owner)->post(route('files.editor.draft'), [
            'public_id' => $file->public_id,
            'format' => 'html',
            'body' => '<p>Half a sentence</p>',
        ])->assertOk();

        // No navigation header: an ordinary subresource request.
        $this->actingAs($owner)->get('/dashboard')->assertOk();

        // And the autosave keeps working, which is the one request that must.
        $this->actingAs($owner)->post(route('files.editor.draft'), [
            'public_id' => $file->public_id,
            'format' => 'html',
            'body' => '<p>Half a sentence more</p>',
        ])->assertOk();
    }

    /**
     * A write that produces nothing is refused, not saved.
     *
     * The guard rather than the two defects it would have caught: `addHtml()`
     * parses with `loadXML` and libxml's answer to markup it dislikes is to
     * abandon the parse silently, so the class of bug is "the document is
     * empty and the save said it worked". A refusal costs one save; the
     * alternative costs the document.
     */
    public function test_a_write_that_produces_nothing_is_refused(): void
    {
        $owner = $this->staff();
        $file = $this->wordFile($owner, '<p>Before</p>');

        $converter = app(WordDocumentConverter::class);
        $destination = tempnam(sys_get_temp_dir(), 'doctrack').'.docx';

        // Unparseable to libxml, which is the only way to reach the guard:
        // a tag closed by the wrong one. A bare `&` no longer qualifies,
        // because PHPWord escapes that itself and output escaping now carries
        // it through the writer — which is the fix the tests above assert.
        $this->expectException(RuntimeException::class);

        try {
            $converter->toDocx('<p>Finance<em>and Admin</p>', $destination);
        } finally {
            @unlink($destination);
            $this->assertSame(1, $file->refresh()->versionNumber());
        }
    }
}
