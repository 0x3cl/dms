<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\FileText;
use App\Models\Folder;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Services\Files\FolderService;
use App\Services\Files\TextExtractor;
use App\Services\Files\TextIndex;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Finding a file by what it says.
 *
 * The properties worth pinning are the ones that make this safe rather than the
 * ones that make it work: the index adds no reach, an unreadable file is an
 * upload that still succeeds, and OCR is labelled as the guess it is.
 */
class ContentSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        Storage::fake('public');
    }

    private function staff(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Roles::STAFF);

        return $user;
    }

    private function root(User $user): Folder
    {
        return app(FolderService::class)->rootFor($user);
    }

    /**
     * Stored and indexed, which is what every real door does — `FileStorage`
     * writes bytes and the indexing sits beside the thumbnail at each caller.
     */
    private function textFile(User $user, string $name, string $body): File
    {
        $file = app(FileStorage::class)->store(
            UploadedFile::fake()->createWithContent($name, $body),
            $this->root($user),
            $user,
        );

        app(TextIndex::class)->index($file);

        return $file;
    }

    // ---- Extraction --------------------------------------------------------

    public function test_a_plain_text_upload_is_indexed_as_it_arrives(): void
    {
        $user = $this->staff();

        $file = app(\App\Services\Files\FileManager::class)->upload(
            $user,
            $this->root($user),
            UploadedFile::fake()->createWithContent('notes.txt', 'The dye trials for cotton yarn.'),
        );

        $text = FileText::query()->where('file_id', $file->id)->sole();

        $this->assertSame(TextExtractor::SOURCE_PLAIN, $text->source);
        $this->assertStringContainsString('dye trials', (string) $text->body);
        $this->assertNotNull($text->extracted_at);
    }

    /** A format nothing can read is a file with no text, not a failed upload. */
    public function test_an_unreadable_format_is_simply_not_indexed(): void
    {
        $user = $this->staff();

        $file = app(FileStorage::class)->store(
            UploadedFile::fake()->create('archive.zip', 4, 'application/zip'),
            $this->root($user),
            $user,
        );

        app(TextIndex::class)->index($file);

        $this->assertSame(0, FileText::query()->where('file_id', $file->id)->count());
        $this->assertDatabaseHas('files', ['id' => $file->id]);
    }

    public function test_a_file_over_the_read_ceiling_is_not_indexed(): void
    {
        $user = $this->staff();
        $file = $this->textFile($user, 'log.txt', 'searchable');

        $file->forceFill(['size_bytes' => TextExtractor::MAX_BYTES + 1])->save();
        FileText::query()->where('file_id', $file->id)->delete();

        app(TextIndex::class)->index($file);

        $this->assertSame(0, FileText::query()->where('file_id', $file->id)->count());
    }

    /** Indexed once; a second pass is a no-op unless forced. */
    public function test_a_version_is_not_re_read_without_force(): void
    {
        $user = $this->staff();
        $file = $this->textFile($user, 'notes.txt', 'first words');

        $text = FileText::query()->where('file_id', $file->id)->sole();
        $text->forceFill(['body' => 'hand edited'])->save();

        app(TextIndex::class)->index($file);
        $this->assertSame('hand edited', (string) $text->fresh()->body);

        app(TextIndex::class)->index($file, force: true);
        $this->assertStringContainsString('first words', (string) $text->fresh()->body);
    }

    /**
     * A replacement adds a row rather than overwriting one: the text a reader
     * searched last week belongs to the version they downloaded.
     */
    public function test_a_replacement_indexes_the_new_version_beside_the_old(): void
    {
        $user = $this->staff();
        $file = $this->textFile($user, 'notes.txt', 'the first draft');

        app(\App\Services\Files\FileManager::class)->replace(
            $user,
            $file,
            UploadedFile::fake()->createWithContent('notes.txt', 'the second draft'),
        );

        $rows = FileText::query()->where('file_id', $file->id)->orderBy('version')->get();

        $this->assertCount(2, $rows);
        $this->assertStringContainsString('first draft', (string) $rows[0]->body);
        $this->assertStringContainsString('second draft', (string) $rows[1]->body);
    }

    // ---- Searching ---------------------------------------------------------

    public function test_a_search_finds_a_file_by_a_phrase_inside_it(): void
    {
        $user = $this->staff();
        $this->textFile($user, 'minutes.txt', 'Procurement of loom spare parts was approved.');

        $this->actingAs($user)->get('/files?search=loom spare')
            ->assertInertia(fn ($page) => $page
                ->has('files.data', 1)
                ->where('files.data.0.name', 'minutes.txt'));
    }

    /** The row says why it is there, and never by its own name. */
    public function test_a_content_match_carries_an_excerpt(): void
    {
        $user = $this->staff();
        $this->textFile($user, 'minutes.txt', 'Procurement of loom spare parts was approved.');

        $this->actingAs($user)->get('/files?search=loom')
            ->assertInertia(fn ($page) => $page
                ->where('files.data.0.text_match.source', TextExtractor::SOURCE_PLAIN)
                ->where('files.data.0.text_match.excerpt', fn (string $excerpt) => str_contains($excerpt, 'loom')));
    }

    /** A row that matched on its name has already explained itself. */
    public function test_a_name_match_carries_no_excerpt(): void
    {
        $user = $this->staff();
        $this->textFile($user, 'minutes.txt', 'minutes of the meeting');

        $this->actingAs($user)->get('/files?search=minutes')
            ->assertInertia(fn ($page) => $page->where('files.data.0.text_match', null));
    }

    /**
     * The index adds no reach whatsoever. It is a clause on the files query, so
     * every access rule the listing already applied is still in force.
     */
    public function test_the_index_does_not_widen_what_anybody_can_see(): void
    {
        $owner = $this->staff();
        $this->textFile($owner, 'secret.txt', 'the unique phrase nobody else should find');

        $stranger = $this->staff();

        $this->actingAs($stranger)->get('/files?search=unique phrase')
            ->assertInertia(fn ($page) => $page->has('files.data', 0));
    }

    /** The register searches contents too, which is where a phrase is quoted. */
    public function test_the_document_register_searches_contents(): void
    {
        $user = $this->staff();
        $file = $this->textFile($user, 'circular.txt', 'All divisions are to submit the annual inventory.');

        \App\Models\Document::factory()->create([
            'user_id' => $user->id,
            'uploader_name' => $user->name,
            'file_id' => $file->id,
            'title' => 'Untitled filing',
            'visibility' => 'public',
        ]);

        $this->actingAs($user)->get('/documents?search=annual inventory&tab=uploaded')
            ->assertInertia(fn ($page) => $page->has('documents.data', 1));
    }

    // ---- The backfill command ----------------------------------------------

    public function test_the_backfill_command_is_a_dry_run_by_default(): void
    {
        $user = $this->staff();
        $file = $this->textFile($user, 'notes.txt', 'something to find');
        FileText::query()->where('file_id', $file->id)->delete();

        $this->artisan('files:index-text')
            ->expectsOutputToContain('Would index 1 file(s).')
            ->assertSuccessful();

        $this->assertSame(0, FileText::query()->count());

        $this->artisan('files:index-text', ['--apply' => true])->assertSuccessful();

        $this->assertSame(1, FileText::query()->count());
    }

    // ---- OCR ----------------------------------------------------------------

    /**
     * OCR is the one extractor whose output is a guess, which is why it has a
     * source of its own — a search result found through it is a transcription
     * nobody has checked, and the row says so.
     */
    public function test_ocr_output_is_labelled_as_a_guess(): void
    {
        $user = $this->staff();
        $file = $this->textFile($user, 'scan.txt', 'anything');

        FileText::query()->where('file_id', $file->id)->update([
            'source' => TextExtractor::SOURCE_OCR,
            'body' => 'HANDWRITTEN MEMORANDUM',
        ]);

        $this->actingAs($user)->get('/files?search=HANDWRITTEN')
            ->assertInertia(fn ($page) => $page->where('files.data.0.text_match.source', TextExtractor::SOURCE_OCR));
    }

    /** Which formats are even attempted, so the backfill does not read a video. */
    public function test_the_extractor_states_what_it_handles(): void
    {
        $extractor = app(TextExtractor::class);

        foreach (['txt', 'md', 'csv', 'docx', 'xlsx', 'pdf', 'png', 'jpg'] as $extension) {
            $this->assertTrue($extractor->handles($extension), $extension.' should be indexable.');
        }

        foreach (['zip', 'mp4', 'pptx', 'doc'] as $extension) {
            $this->assertFalse($extractor->handles($extension), $extension.' should not be indexable.');
        }
    }

    /** Text is bounded on the way in, because an export is routinely enormous. */
    public function test_extracted_text_is_bounded(): void
    {
        $user = $this->staff();
        $file = $this->textFile($user, 'log.txt', str_repeat('a', TextExtractor::MAX_CHARACTERS + 5_000));

        $text = FileText::query()->where('file_id', $file->id)->sole();

        $this->assertSame(TextExtractor::MAX_CHARACTERS, (int) $text->characters);
    }
}
