<?php

namespace Tests\Feature;

use App\Enums\FileCategory;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Narrowing the register by what the file actually is.
 *
 * The register already had two "what kind" filters and neither answered this
 * one: a type group is how the office arranges its picker and a type is what
 * somebody filed the document *as*, and both are free to disagree with the
 * bytes — a document filed under "Dataset or Spreadsheet" holding a `.docx`
 * is ordinary office work. So "show me the spreadsheets" cannot be answered
 * from the type without lying, which is what `FileCategory` is for.
 *
 * Two properties are under test: the filter narrows to the right rows, and the
 * kinds *offered* are the whole of `FileCategory` whatever the register holds
 * — the same list the file manager's own filter ships, because the word means
 * the same thing on both screens.
 */
class DocumentFileCategoryFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        Storage::fake('public');
    }

    private function file(User $uploader, string $title, UploadedFile $file): Document
    {
        $this->actingAs($uploader)->post('/documents', [
            'title' => $title,
            'document_type_id' => DocumentType::query()->where('code', 'MEMO')->value('id'),
            'visibility' => 'public',
            'file' => $file,
        ])->assertSessionHasNoErrors();

        return Document::query()->where('title', $title)->sole();
    }

    /** @return array<string, mixed> */
    private function props(User $user, string $query = ''): array
    {
        return $this->actingAs($user)->get('/documents'.$query)->assertOk()->viewData('page')['props'];
    }

    public function test_the_register_narrows_to_the_kind_of_file_asked_for(): void
    {
        $uploader = User::factory()->superadmin()->create();

        $this->file($uploader, 'Quarterly Figures', UploadedFile::fake()->create('figures.xlsx', 16));
        $this->file($uploader, 'Turnover Memo', UploadedFile::fake()->create('memo.docx', 16));
        $this->file($uploader, 'Site Photo', UploadedFile::fake()->create('site.jpg', 16, 'image/jpeg'));

        $titles = fn (string $category): array => collect(
            $this->props($uploader, '?tab=mine&category='.$category)['documents']['data'],
        )->pluck('title')->sort()->values()->all();

        $this->assertSame(['Quarterly Figures'], $titles('spreadsheet'));
        $this->assertSame(['Turnover Memo'], $titles('document'));
        $this->assertSame(['Site Photo'], $titles('image'));
    }

    /**
     * A filter nobody asked for narrows nothing, and a word that is not a
     * category is not an error.
     *
     * `FileCategory::tryFrom()` is what reads the query string, so a stale
     * bookmark or a hand-typed value falls through to the whole register
     * rather than to an empty one — the same reading the tab resolver takes.
     */
    public function test_an_absent_or_unknown_category_leaves_the_register_whole(): void
    {
        $uploader = User::factory()->superadmin()->create();

        $this->file($uploader, 'Quarterly Figures', UploadedFile::fake()->create('figures.xlsx', 16));
        $this->file($uploader, 'Turnover Memo', UploadedFile::fake()->create('memo.docx', 16));

        $this->assertCount(2, $this->props($uploader, '?tab=mine')['documents']['data']);
        $this->assertCount(2, $this->props($uploader, '?tab=mine&category=')['documents']['data']);
        $this->assertCount(2, $this->props($uploader, '?tab=mine&category=sideways')['documents']['data']);
    }

    /**
     * The vocabulary is the whole of `FileCategory`, and it does not move.
     *
     * Deriving it from the extensions on file is the tempting version and it
     * was tried: an office whose register is all PDFs then gets a dropdown
     * with one entry, which reads as a broken control, and the same word is
     * offered unconditionally in My Files — so two screens disagreed about
     * which filters exist. An empty result is a complete answer.
     */
    public function test_every_kind_is_offered_whatever_the_register_holds(): void
    {
        $uploader = User::factory()->superadmin()->create();

        $expected = collect(FileCategory::options())->pluck('value')->all();

        $this->assertSame($expected, collect($this->props($uploader)['categories'])->pluck('value')->all());

        $this->file($uploader, 'Turnover Memo', UploadedFile::fake()->create('memo.docx', 16));

        $this->assertSame($expected, collect($this->props($uploader)['categories'])->pluck('value')->all());
    }

    /** The chosen category comes back on the filters prop, so the dialog reopens on it. */
    public function test_the_chosen_category_is_echoed_back_to_the_dialog(): void
    {
        $uploader = User::factory()->superadmin()->create();

        $this->assertSame('', $this->props($uploader)['filters']['category']);
        $this->assertSame('image', $this->props($uploader, '?category=image')['filters']['category']);
        $this->assertSame('', $this->props($uploader, '?category=sideways')['filters']['category']);
    }
}
