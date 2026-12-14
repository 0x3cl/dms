<?php

namespace Tests\Feature;

use App\Enums\DocumentStamp;
use App\Models\Document;
use App\Models\User;
use App\Services\Documents\WordCoverPage;
use App\Services\Files\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * A cover page at the front of a Word document.
 *
 * This is the format family it was assumed could not be written into. A
 * `.docx` is a zip of XML parts and `ext-zip` is present, so the assumption
 * was about a *library* — PhpWord, which this project does not carry — and
 * not about the format.
 *
 * **What these tests are really about is not corrupting somebody's
 * document.** Word reports a malformed part as unreadable content and
 * refuses to open the file at all, so a bad stamp is far worse than none.
 * Every one of them reads the rebuilt archive back and parses what was
 * written.
 */
class WordCoverPageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A genuine minimal `.docx` — the parts Word actually requires, zipped.
     *
     * Built rather than fixtured so the test states what it is working
     * against: a document with no images, which is the case that needs the
     * `png` content type added.
     */
    private function document(
        string $body = '<w:p><w:r><w:t>Original content</w:t></w:r></w:p>',
        bool $selfClosingRels = false,
    ): string {
        $path = tempnam(sys_get_temp_dir(), 'src').'.docx';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $zip->addFromString('[Content_Types].xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            .'</Types>');

        $zip->addFromString('_rels/.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'</Relationships>');

        /*
         * **The two spellings of "no relationships", because the difference
         * was a real defect.** A `.docx` carrying no images, hyperlinks or
         * headers writes a *self-closing* root, and the relationship was
         * appended by replacing `</Relationships>` — which matched nothing, so
         * the symbol's relationship was never written while the stamp was
         * stored and the row marked as carrying the code. This fixture used
         * the explicit closing tag, which is exactly why nothing caught it.
         */
        $zip->addFromString('word/_rels/document.xml.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .($selfClosingRels
                ? '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>'
                : '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"></Relationships>'));

        $zip->addFromString('word/document.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:body>'.$body.'<w:sectPr><w:pgSz w:w="11906" w:h="16838"/></w:sectPr></w:body>'
            .'</w:document>');

        $zip->close();

        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    /** Read one part back out of a built archive. */
    private function part(string $bytes, string $name): string|false
    {
        $path = tempnam(sys_get_temp_dir(), 'read').'.docx';
        file_put_contents($path, $bytes);

        $zip = new ZipArchive;
        $zip->open($path);
        $content = $zip->getFromName($name);
        $zip->close();
        unlink($path);

        return $content;
    }

    private function cover(): array
    {
        return [
            'code' => 'MEMO-20261124-0001',
            'title' => 'Office Hours & Attendance <2026>',
            'type' => 'Memorandum',
            'visibility' => 'Private',
            'visibility_note' => 'Only you and the people you tag.',
            'uploader' => 'Carl Llemos',
            'filed_on' => '24 November 2026',
        ];
    }

    public function test_a_cover_page_is_added_and_every_part_still_parses(): void
    {
        $stamped = app(WordCoverPage::class)->add(
            $this->document(),
            $this->cover(),
            (string) file_get_contents(public_path('icon-192.png')),
        );

        $this->assertNotNull($stamped, 'A plain Word document should take a cover page.');

        foreach (['word/document.xml', 'word/_rels/document.xml.rels', '[Content_Types].xml'] as $name) {
            $xml = $this->part($stamped, $name);

            $this->assertIsString($xml, "[{$name}] is missing from the rebuilt archive.");
            $this->assertNotFalse(
                simplexml_load_string($xml),
                "[{$name}] is not well-formed, which Word reports as unreadable content.",
            );
        }

        // The symbol is really there: a relationship pointing at a missing
        // target is exactly the damage a naive check would miss.
        $this->assertNotFalse($this->part($stamped, 'word/media/doctrack-code.png'));
    }

    public function test_the_original_content_survives_and_comes_after_the_cover(): void
    {
        $stamped = app(WordCoverPage::class)->add(
            $this->document(),
            $this->cover(),
            (string) file_get_contents(public_path('icon-192.png')),
        );

        $document = (string) $this->part($stamped, 'word/document.xml');

        $this->assertStringContainsString('Original content', $document);
        $this->assertStringContainsString('MEMO-20261124-0001', $document);
        $this->assertStringContainsString('Memorandum', $document);
        $this->assertStringContainsString('Private', $document);

        // The cover comes first, and a page break separates it from the
        // document's own first paragraph.
        $this->assertLessThan(
            strpos($document, 'Original content'),
            strpos($document, 'MEMO-20261124-0001'),
        );
        $this->assertLessThan(
            strpos($document, 'Original content'),
            strpos($document, 'w:type="page"'),
        );

        // And it is inside the section, not after `sectPr`, or the page
        // would not take the document's own size and margins.
        $this->assertLessThan(strpos($document, '<w:sectPr>'), strpos($document, 'MEMO-20261124-0001'));
    }

    /**
     * A title with XML in it must not break the part.
     *
     * A document title is arbitrary user input and lands in a `w:t`
     * element, so an ampersand or an angle bracket typed into the register
     * would be a malformed document rather than a stamped one.
     */
    public function test_a_title_containing_markup_is_escaped(): void
    {
        $stamped = app(WordCoverPage::class)->add(
            $this->document(),
            $this->cover(),
            (string) file_get_contents(public_path('icon-192.png')),
        );

        $document = (string) $this->part($stamped, 'word/document.xml');

        $this->assertNotFalse(simplexml_load_string($document));
        $this->assertStringContainsString('Office Hours &amp; Attendance &lt;2026&gt;', $document);
    }

    /** `png` is declared where the document had no images of its own. */
    public function test_the_png_content_type_is_declared_once(): void
    {
        $stamped = app(WordCoverPage::class)->add(
            $this->document(),
            $this->cover(),
            (string) file_get_contents(public_path('icon-192.png')),
        );

        $types = (string) $this->part($stamped, '[Content_Types].xml');

        $this->assertSame(1, substr_count($types, 'Extension="png"'));
    }

    /** Running twice must not stack two cover pages. */
    public function test_a_document_already_stamped_is_left_alone(): void
    {
        $service = app(WordCoverPage::class);
        $png = (string) file_get_contents(public_path('icon-192.png'));

        $once = $service->add($this->document(), $this->cover(), $png);

        $this->assertNotNull($once);
        $this->assertNull(
            $service->add($once, $this->cover(), $png),
            'A second cover page is not a correction of the first.',
        );
    }

    /** Anything that is not a Word document is refused rather than mangled. */
    public function test_bytes_that_are_not_a_word_document_are_refused(): void
    {
        $service = app(WordCoverPage::class);
        $png = (string) file_get_contents(public_path('icon-192.png'));

        $this->assertNull($service->add('not a zip at all', $this->cover(), $png));

        // A zip, but not a Word document — the parts it needs are absent.
        $path = tempnam(sys_get_temp_dir(), 'plain').'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('readme.txt', 'hello');
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        $this->assertNull($service->add($bytes, $this->cover(), $png));
    }

    /** And end to end: an uploaded .docx comes back with its cover. */
    public function test_an_uploaded_word_document_is_stamped(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/files/upload', [
            'folder' => app(FolderService::class)->rootFor($user)->public_id,
            'files' => [UploadedFile::fake()->createWithContent('memo.docx', $this->document())],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $document = Document::query()->sole();

        $this->assertSame(DocumentStamp::Docx, $document->stamp);

        $stored = (string) Storage::disk($document->file->disk)->get($document->file->storage_path);

        $this->assertStringContainsString($document->code, (string) $this->part($stored, 'word/document.xml'));
        $this->assertNotFalse($this->part($stored, 'word/media/doctrack-code.png'));
    }

    /**
     * A document with no relationships at all is still stamped properly.
     *
     * The regression. Before this, such a document came back with the cover
     * paragraph referencing `rIdDocTrackCode` and no relationship of that id
     * anywhere — which Word reports as unreadable content — and `verify()`
     * passed it, because the parts still parsed.
     */
    public function test_a_document_with_a_self_closing_relationships_root_is_still_stamped(): void
    {
        $stamped = app(WordCoverPage::class)->add(
            $this->document(selfClosingRels: true),
            $this->cover(),
            'PNGBYTES',
        );

        $this->assertNotNull($stamped, 'a document with no relationships must still be stampable');

        $rels = (string) $this->part($stamped, 'word/_rels/document.xml.rels');

        $this->assertStringContainsString('rIdDocTrackCode', $rels);
        $this->assertStringContainsString('media/doctrack-code.png', $rels);
        $this->assertNotFalse(simplexml_load_string($rels));
        // And the paragraph's reference now resolves to something.
        $this->assertStringContainsString('rIdDocTrackCode', (string) $this->part($stamped, 'word/document.xml'));
    }

    /**
     * The cover comes back out, leaving the author's document.
     *
     * This is what the document editor opens: the cover page is *this
     * application's* mark rather than the author's content, so it must neither
     * be shown as editable text nor carried forward. See `DocumentEditor`.
     */
    public function test_a_cover_page_is_removed_leaving_the_original_content(): void
    {
        $cover = app(WordCoverPage::class);

        $stamped = $cover->add($this->document(), $this->cover(), 'PNGBYTES');
        $this->assertNotNull($stamped);

        $stripped = $cover->remove((string) $stamped);
        $this->assertNotNull($stripped, 'a cover page this class wrote must be one it can remove');

        $document = (string) $this->part($stripped, 'word/document.xml');

        $this->assertStringContainsString('Original content', $document);
        $this->assertStringNotContainsString('MEMO-20261124-0001', $document);
        $this->assertStringNotContainsString('rIdDocTrackCode', $document);
        // Still a document Word will open.
        $this->assertNotFalse(simplexml_load_string($document));
        // The section properties are untouched — they were never in the block.
        $this->assertStringContainsString('<w:sectPr>', $document);
    }

    public function test_an_unstamped_document_has_no_cover_to_remove(): void
    {
        // Null is "there is none", not a failure — and the editor reads it as
        // the ordinary case rather than as a refusal.
        $this->assertNull(app(WordCoverPage::class)->remove($this->document()));
    }

    /**
     * A page break of the author's own is never mistaken for ours.
     *
     * Without the marker check this would be "delete everything before the
     * first page break", which on a document whose author put one there
     * deletes their first page — silently, and with no way back.
     */
    public function test_an_authors_own_page_break_is_not_mistaken_for_a_cover(): void
    {
        $body = '<w:p><w:r><w:t>Their title page</w:t></w:r></w:p>'
            .'<w:p><w:r><w:br w:type="page"/></w:r></w:p>'
            .'<w:p><w:r><w:t>Chapter one</w:t></w:r></w:p>';

        $this->assertNull(app(WordCoverPage::class)->remove($this->document($body)));
    }

    /**
     * A cover written before the relationship bug was fixed is still
     * removable, which is what lets the editor repair one.
     *
     * The marker is read from `word/document.xml`, where the paragraph is,
     * rather than from the relationships part — so a half-written stamp is
     * recognised, lifted out, and redrawn correctly when the edit is saved.
     */
    public function test_a_cover_whose_relationship_was_never_written_is_still_removable(): void
    {
        $cover = app(WordCoverPage::class);
        $stripped = $cover->remove($this->halfStamped($cover));

        $this->assertNotNull($stripped);
        $this->assertStringContainsString('Original content', (string) $this->part($stripped, 'word/document.xml'));
    }

    /**
     * A half-stamped document is repaired by declaring the missing
     * relationship — and by nothing else.
     *
     * This is the state the self-closing-root defect left on disk: the cover
     * block in `word/document.xml`, the symbol in `word/media`, and nothing
     * pointing one at the other. Word calls that unreadable content and a
     * browser renderer draws a broken image where the code should be.
     *
     * The assertion that matters is the second one: the author's content and
     * the cover block are **untouched**. A repair that re-stamped would redraw
     * the cover from the document's current title and classification, so one
     * reclassified since would come back saying something the printed copy
     * does not.
     */
    public function test_a_half_stamped_document_is_repaired(): void
    {
        $cover = app(WordCoverPage::class);
        $half = $this->halfStamped($cover);

        $repaired = $cover->repair($half);

        $this->assertNotNull($repaired, 'a document missing only its relationship must be repairable');

        $rels = (string) $this->part((string) $repaired, 'word/_rels/document.xml.rels');
        $this->assertStringContainsString('rIdDocTrackCode', $rels);
        $this->assertStringContainsString('media/doctrack-code.png', $rels);
        $this->assertNotFalse(simplexml_load_string($rels));

        // The author's document is not what was wrong with it.
        $this->assertSame(
            $this->part($half, 'word/document.xml'),
            $this->part((string) $repaired, 'word/document.xml'),
        );
        $this->assertSame(
            $this->part($half, 'word/media/doctrack-code.png'),
            $this->part((string) $repaired, 'word/media/doctrack-code.png'),
        );
    }

    /**
     * Everything else answers null, which is what makes the sweep safe to run
     * over a whole store: a correctly stamped document and one that was never
     * stamped are both left exactly as they are.
     */
    public function test_only_a_half_stamped_document_is_repaired(): void
    {
        $cover = app(WordCoverPage::class);

        $this->assertNull($cover->repair($this->document()), 'an unstamped document has nothing to repair');
        $this->assertNull(
            $cover->repair((string) $cover->add($this->document(), $this->cover(), 'PNGBYTES')),
            'a correctly stamped document has nothing to repair',
        );
        $this->assertNull($cover->repair('not a zip at all'));
    }

    /**
     * A half-stamped document must not be given a *second* cover page.
     *
     * The guard asked the relationships part, which is the part the defect
     * emptied — so a document with a cover page already on its first page
     * answered "not stamped", and anything that re-stamped it stacked a
     * second one on top. It asks `word/document.xml` now, which is where the
     * block actually is.
     */
    public function test_a_half_stamped_document_is_not_given_a_second_cover(): void
    {
        $cover = app(WordCoverPage::class);
        $half = $this->halfStamped($cover);

        $this->assertNull($cover->add($half, $this->cover(), 'PNGBYTES'));
    }

    /** The archive as the old writer left it: cover and symbol, no relationship. */
    private function halfStamped(WordCoverPage $cover): string
    {
        $stamped = $cover->add($this->document(), $this->cover(), 'PNGBYTES');
        $this->assertNotNull($stamped);

        $path = tempnam(sys_get_temp_dir(), 'half').'.docx';
        file_put_contents($path, (string) $stamped);

        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString('word/_rels/document.xml.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>');
        $zip->close();

        $half = (string) file_get_contents($path);
        unlink($path);

        return $half;
    }
}
