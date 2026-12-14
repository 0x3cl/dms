<?php

namespace App\Services\Documents;

use Illuminate\Support\Facades\Log;
use Throwable;
use ZipArchive;

/**
 * A cover page at the front of a Word document.
 *
 * **This is the format family it was assumed could not be written into.** A
 * `.docx` is a zip of XML parts and `ext-zip` is present, so the assumption
 * was about a *library* — PhpWord, which this project does not carry — and
 * not about the format. What a cover page needs is four edits to that zip,
 * all of them additive:
 *
 *   1. the symbol into `word/media/`,
 *   2. a relationship pointing at it,
 *   3. a `png` default in `[Content_Types].xml`, where one is missing,
 *   4. a block of paragraphs at the top of `word/document.xml`'s body.
 *
 * Nothing existing is rewritten, which is what makes this safe enough to do
 * at all: the document's own styles, numbering, headers and content are
 * untouched, and the inserted block carries every namespace it uses on its
 * own elements rather than relying on the root declaring them.
 *
 * **It verifies before it returns.** Word refuses a malformed part outright
 * — the file opens as "unreadable content" — so a stamp that corrupted
 * somebody's document would be far worse than no stamp. The rebuilt archive
 * is reopened, every part this touched is re-read, and the XML is parsed; a
 * failure anywhere discards the result and the original bytes are kept.
 */
class WordCoverPage
{
    /** The symbol's side in EMUs — 914,400 to the inch, so this is 1.6in. */
    private const SYMBOL_EMU = 1463040;

    /** Where the symbol is stored inside the archive. */
    private const MEDIA_PATH = 'word/media/doctrack-code.png';

    /** A relationship id unlikely to collide with the document's own. */
    private const REL_ID = 'rIdDocTrackCode';

    /**
     * Return the document with a cover page, or null to keep the original.
     *
     * @param  array<string, string|null>  $cover
     */
    public function add(string $bytes, array $cover, string $symbolPng): ?string
    {
        $source = tempnam(sys_get_temp_dir(), 'docx');
        $working = tempnam(sys_get_temp_dir(), 'docx');

        try {
            file_put_contents($source, $bytes);
            copy($source, $working);

            $zip = new ZipArchive;

            if ($zip->open($working) !== true) {
                return null;
            }

            $document = $zip->getFromName('word/document.xml');
            $rels = $zip->getFromName('word/_rels/document.xml.rels');
            $types = $zip->getFromName('[Content_Types].xml');

            // Not a Word document, or one whose parts are named unusually.
            // Either way this is not something to guess at.
            if ($document === false || $rels === false || $types === false) {
                $zip->close();

                return null;
            }

            /*
             * Already stamped — a second cover page is not a correction of
             * the first, and re-running must not stack them.
             *
             * Asked of **document.xml**, not of the relationships part, and
             * that is the correction rather than a tidy-up. A document half
             * stamped by the self-closing-root defect carries the cover block
             * and no relationship, so asking the rels part answered "not
             * stamped" about a document with a cover page already on its first
             * page — and the repair for a missing relationship would have been
             * a second cover. Either part naming the symbol means a stamp has
             * been written; putting it right is `repair()`'s job.
             */
            if (str_contains($document, self::REL_ID) || str_contains($rels, self::REL_ID)) {
                $zip->close();

                return null;
            }

            $zip->addFromString(self::MEDIA_PATH, $symbolPng);
            $zip->addFromString('word/_rels/document.xml.rels', $this->withRelationship($rels));
            $zip->addFromString('[Content_Types].xml', $this->withPngType($types));
            $zip->addFromString('word/document.xml', $this->withCover($document, $cover));

            $zip->close();

            $stamped = (string) file_get_contents($working);

            return $this->verify($stamped) ? $stamped : null;
        } catch (Throwable $e) {
            Log::warning('Adding a cover page to a Word document failed; its bytes are unchanged.', [
                'error' => $e->getMessage(),
            ]);

            return null;
        } finally {
            @unlink($source);
            @unlink($working);
        }
    }

    /**
     * Declare the relationship a half-stamped document is missing, or null.
     *
     * **This exists because a defect shipped and the bytes it wrote are still
     * on disk.** `withRelationship()` appended to `</Relationships>`, and a
     * `.docx` carrying no images, hyperlinks or headers writes a self-closing
     * `<Relationships/>` root — so on exactly those documents the cover block
     * and the symbol were written and the one line making `r:embed` resolvable
     * was not. Word calls that unreadable content; a browser renderer draws a
     * broken image where the code should be; and the row said the bytes
     * carried their code the whole time.
     *
     * Fixing the writer stops it happening again and does nothing for the
     * documents already filed, which are the ones people are looking at. This
     * is the other half: it writes the missing line and nothing else.
     *
     * **It is a repair and not a re-stamp.** Re-stamping would mean removing
     * the cover and drawing a fresh one, which rewrites the author's document
     * to fix a line of ours — and `coverFor()` reads the document's *current*
     * title and classification, so a document reclassified since would come
     * back saying something the printed copy does not. The block that is there
     * is the block `add()` wrote. All it lacks is the pointer.
     *
     * Returns null when there is nothing to repair, which is every correctly
     * stamped document and every document that was never stamped — so this is
     * safe to run over a whole store.
     */
    public function repair(string $bytes): ?string
    {
        $source = tempnam(sys_get_temp_dir(), 'docx');
        $working = tempnam(sys_get_temp_dir(), 'docx');

        try {
            file_put_contents($source, $bytes);
            copy($source, $working);

            $zip = new ZipArchive;

            if ($zip->open($working) !== true) {
                return null;
            }

            $document = $zip->getFromName('word/document.xml');
            $rels = $zip->getFromName('word/_rels/document.xml.rels');
            $types = $zip->getFromName('[Content_Types].xml');
            $media = $zip->getFromName(self::MEDIA_PATH);

            if ($document === false || $rels === false || $types === false) {
                $zip->close();

                return null;
            }

            /*
             * Three conditions, and all three are what *this* defect looks
             * like: our cover block is in the document, our relationship is
             * not declared, and the symbol is in the archive waiting to be
             * pointed at. A document missing the symbol itself is a different
             * fault and is left alone — inventing a QR label here would mean
             * drawing one from a tracking code this class has never been told.
             */
            if (! str_contains($document, self::REL_ID)
                || str_contains($rels, self::REL_ID)
                || ! is_string($media) || $media === '') {
                $zip->close();

                return null;
            }

            $zip->addFromString('word/_rels/document.xml.rels', $this->withRelationship($rels));
            // The PNG default goes in the same breath: a document that lost
            // the relationship through this defect may equally have been one
            // with no images, and Word refuses an undeclared part.
            $zip->addFromString('[Content_Types].xml', $this->withPngType($types));

            $zip->close();

            $repaired = (string) file_get_contents($working);

            return $this->verify($repaired) ? $repaired : null;
        } catch (Throwable $e) {
            Log::warning('Repairing a stamped Word document failed; its bytes are unchanged.', [
                'error' => $e->getMessage(),
            ]);

            return null;
        } finally {
            @unlink($source);
            @unlink($working);
        }
    }

    /**
     * Return the document with **our** cover page taken out, or null.
     *
     * The document editor needs this, and the reason is worth stating
     * precisely. A cover page is *this application's* mark, not the author's
     * content — so the editor must neither show it as editable text nor carry
     * it forward. `WordDocumentConverter` reads a subset with no images and no
     * page geometry, so leaving the block in place would flatten the symbol
     * away and turn the code, the title and the provenance into five ordinary
     * paragraphs somebody can retype or delete. The honest cycle is to strip
     * the mark before editing and let `DocumentRegistrar::stampFile()` draw a
     * fresh one after the save, which is what it already does after any other
     * replacement.
     *
     * **It removes exactly what `add()` wrote, and refuses anything else.**
     * The block is inserted immediately after `<w:body>` and ends with
     * `pageBreak()`, so its extent is known rather than guessed: the span runs
     * from the body's first child to the end of the first page-break
     * paragraph, and it is only removed when `REL_ID` — the relationship
     * `add()` minted for the symbol — appears inside that span. Without that
     * last condition this would be "delete everything before the first page
     * break", which on a document whose author put one there deletes their
     * first page.
     *
     * A document stamped by some earlier shape of this code, or by anything
     * else, matches nothing and comes back null — and the editor then refuses
     * to open it rather than quietly editing a mark it cannot redraw.
     *
     * The symbol part and its relationship are deliberately **left in place**.
     * They are unreferenced once the paragraph is gone, which Word and PHPWord
     * both tolerate, and these bytes are a scratch copy fed to a converter
     * rather than anything this stores — so rewriting two more parts would be
     * risk taken for no gain.
     */
    public function remove(string $bytes): ?string
    {
        $source = tempnam(sys_get_temp_dir(), 'docx');
        $working = tempnam(sys_get_temp_dir(), 'docx');

        try {
            file_put_contents($source, $bytes);
            copy($source, $working);

            $zip = new ZipArchive;

            if ($zip->open($working) !== true) {
                return null;
            }

            $document = $zip->getFromName('word/document.xml');

            /*
             * Anchored on `word/document.xml` and not on the relationships
             * part, because the paragraph is the thing being removed and its
             * `r:embed` is the most direct evidence it is ours. It also
             * repairs rather than refuses: a document stamped before the
             * self-closing-root bug above was fixed has the paragraph and no
             * relationship, and opening it in the editor re-stamps it
             * correctly on save.
             */
            if ($document === false || ! str_contains($document, self::REL_ID)) {
                $zip->close();

                return null;
            }

            $stripped = $this->withoutCover($document);

            if ($stripped === null) {
                $zip->close();

                return null;
            }

            $zip->addFromString('word/document.xml', $stripped);
            $zip->close();

            $result = (string) file_get_contents($working);

            // Checked like the insert is, and for the same reason: a part this
            // mangled would be reported by Word as unreadable content, and
            // here it would reach a converter that cannot say why. `parses()`
            // and not `verify()` — see that pair for why.
            return $this->parses($result) ? $result : null;
        } catch (Throwable $e) {
            Log::warning('Removing a cover page from a Word document failed; its bytes are unchanged.', [
                'error' => $e->getMessage(),
            ]);

            return null;
        } finally {
            @unlink($source);
            @unlink($working);
        }
    }

    /**
     * Cut the cover block out of `word/document.xml`, or refuse.
     *
     * The mirror of `withCover()`, and it refuses in the same situations: a
     * body it cannot find the start of, and now also a body whose first
     * content is not a block of ours.
     */
    private function withoutCover(string $document): ?string
    {
        $body = strpos($document, '<w:body>');

        if ($body === false) {
            return null;
        }

        $start = $body + strlen('<w:body>');
        $break = strpos($document, $this->pageBreak(), $start);

        if ($break === false) {
            return null;
        }

        $end = $break + strlen($this->pageBreak());
        $span = substr($document, $start, $end - $start);

        /*
         * The symbol has to be *inside* the span being removed. A document
         * whose author put a page break on their own first page would
         * otherwise lose that page, with the stamp sitting somewhere further
         * down — the one failure that would be both silent and unrecoverable.
         */
        if (! str_contains($span, self::REL_ID)) {
            return null;
        }

        return substr($document, 0, $start).substr($document, $end);
    }

    /**
     * Point a relationship at the symbol.
     *
     * Appended before the closing tag rather than parsed and re-serialised,
     * because re-serialising rewrites the whole part — attribute order,
     * self-closing forms, the XML declaration — and a diff that large over
     * somebody's document is a diff nobody can review.
     */
    private function withRelationship(string $rels): string
    {
        $relationship = '<Relationship Id="'.self::REL_ID.'"'
            .' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image"'
            .' Target="media/doctrack-code.png"/>';

        if (str_contains($rels, '</Relationships>')) {
            return str_replace('</Relationships>', $relationship.'</Relationships>', $rels);
        }

        /*
         * **A document with no relationships at all has a self-closing root**,
         * and this was a real defect rather than a hypothetical: a `.docx`
         * carrying no images, no hyperlinks and no headers writes
         * `<Relationships …/>`, so the `str_replace` above matched nothing,
         * the symbol's relationship was never added — and `verify()` passed
         * anyway, because it only checked that the parts still parsed. The
         * result was a stored document whose `r:embed` named a relationship
         * that did not exist, which Word reports as unreadable content, with
         * the row claiming the bytes carried their code.
         *
         * Found by the document editor refusing every stamped Word document on
         * an installation: `remove()` could not recognise a cover page that
         * `add()` had written only half of. `verify()` now asserts the
         * relationship landed, so this cannot be half-written again.
         */
        return (string) preg_replace(
            '/<Relationships([^>]*)\/>/',
            '<Relationships$1>'.$relationship.'</Relationships>',
            $rels,
            1,
        );
    }

    /**
     * Declare PNG, where the document does not already.
     *
     * A document with no images has no `png` default and Word refuses the
     * part that references one. A document that already has images has it
     * already, and declaring it twice is itself malformed.
     */
    private function withPngType(string $types): string
    {
        if (str_contains($types, 'Extension="png"')) {
            return $types;
        }

        return str_replace(
            '</Types>',
            '<Default Extension="png" ContentType="image/png"/></Types>',
            $types,
        );
    }

    /**
     * Insert the cover block at the very top of the body.
     *
     * After `<w:body>` rather than before `</w:body>`, because a body ends
     * with its `<w:sectPr>` — the section's page size, margins and headers —
     * and anything placed after that is outside the section it belongs to.
     *
     * @param  array<string, string|null>  $cover
     */
    private function withCover(string $document, array $cover): string
    {
        $body = strpos($document, '<w:body>');

        if ($body === false) {
            // A body with attributes, or none at all. Not something to guess
            // at: `verify()` would catch a bad insert, but refusing early is
            // a clearer answer than a mangled one.
            return $document;
        }

        $at = $body + strlen('<w:body>');

        return substr($document, 0, $at).$this->coverXml($cover).substr($document, $at);
    }

    /**
     * The cover page itself: the symbol, the code, and what the document is.
     *
     * Every namespace it uses is declared on the element that uses it. A
     * document's root may or may not declare `a` and `pic` — most do not
     * until they hold a picture — and a part referencing an undeclared
     * prefix is malformed, which Word reports as unreadable content rather
     * than as a missing image.
     *
     * @param  array<string, string|null>  $cover
     */
    private function coverXml(array $cover): string
    {
        $lines = array_values(array_filter([
            [$cover['code'] ?? null, 28, true],
            [$cover['title'] ?? null, 32, true],
            [$this->facts($cover), 22, false],
            [$cover['visibility_note'] ?? null, 18, false],
            [$this->provenance($cover), 18, false],
        ], fn (array $line) => ($line[0] ?? '') !== ''));

        $paragraphs = '';

        foreach ($lines as [$text, $halfPoints, $bold]) {
            $paragraphs .= $this->paragraph((string) $text, $halfPoints, $bold);
        }

        // The page break lives in its own paragraph at the end, so the
        // document's own first paragraph starts a fresh page rather than
        // sharing one with the cover.
        return $this->symbolParagraph().$paragraphs.$this->pageBreak();
    }

    private function facts(array $cover): string
    {
        return implode('  ·  ', array_filter([$cover['type'] ?? null, $cover['visibility'] ?? null]));
    }

    private function provenance(array $cover): string
    {
        return implode('  ·  ', array_filter([$cover['uploader'] ?? null, $cover['filed_on'] ?? null]));
    }

    private function symbolParagraph(): string
    {
        $side = self::SYMBOL_EMU;

        // `w:before="0"`, so the symbol sits at the top margin of the page
        // and not wherever the document's default paragraph style happens to
        // start — a template carrying 18pt of space above every paragraph
        // would otherwise push it down the page on some documents and not on
        // others. The PDF cover is placed from the top edge for the same
        // reason; this is the same page from the other door.
        return '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="0" w:after="160"/></w:pPr><w:r><w:drawing>'
            .'<wp:inline xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
            .' distT="0" distB="0" distL="0" distR="0">'
            .'<wp:extent cx="'.$side.'" cy="'.$side.'"/>'
            .'<wp:docPr id="4701" name="Tracking code"/>'
            .'<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
            .'<a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            .'<pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            .'<pic:nvPicPr><pic:cNvPr id="0" name="doctrack-code.png"/><pic:cNvPicPr/></pic:nvPicPr>'
            .'<pic:blipFill>'
            .'<a:blip xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
            .' r:embed="'.self::REL_ID.'"/>'
            .'<a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            .'<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="'.$side.'" cy="'.$side.'"/></a:xfrm>'
            .'<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
            .'</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p>';
    }

    /** One centred line. `w:sz` is in half-points, so 28 is 14pt. */
    private function paragraph(string $text, int $halfPoints, bool $bold): string
    {
        return '<w:p><w:pPr><w:jc w:val="center"/><w:rPr>'
            .($bold ? '<w:b/>' : '')
            .'<w:sz w:val="'.$halfPoints.'"/></w:rPr></w:pPr>'
            .'<w:r><w:rPr>'.($bold ? '<w:b/>' : '').'<w:sz w:val="'.$halfPoints.'"/></w:rPr>'
            // `xml:space` because a centred line of prose may end in a space
            // and Word collapses it otherwise.
            .'<w:t xml:space="preserve">'.$this->escape($text).'</w:t></w:r></w:p>';
    }

    private function pageBreak(): string
    {
        return '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * Is the result still a Word document?
     *
     * Word reports a malformed part as unreadable content and refuses to
     * open the file at all, so this is the difference between a stamp and a
     * destroyed document. Every part written is read back and parsed, and
     * the symbol is confirmed present — a relationship pointing at a missing
     * target is exactly the kind of damage that survives a naive check.
     */
    /**
     * Did `add()` produce a stamped document Word will actually open?
     *
     * Three things, and the second is the one experience added. The parts have
     * to parse; the symbol's **relationship has to be there**, because a part
     * can be perfectly well-formed and still be missing the single line that
     * makes `r:embed` resolvable — which is exactly the shape the
     * self-closing-root bug took, and it was stored and marked as stamped for
     * months; and the symbol itself has to be in the archive.
     */
    private function verify(string $bytes): bool
    {
        return $this->inArchive($bytes, function (ZipArchive $zip): bool {
            if (! $this->partsParse($zip)) {
                return false;
            }

            $rels = $zip->getFromName('word/_rels/document.xml.rels');
            $media = $zip->getFromName(self::MEDIA_PATH);

            return is_string($rels)
                && str_contains($rels, self::REL_ID)
                && is_string($media)
                && $media !== '';
        });
    }

    /**
     * Did `remove()` produce a document Word will still open?
     *
     * Deliberately **not** `verify()`, and the difference is the point: what
     * comes out of a removal is an *unstamped* document, so asserting the
     * symbol's relationship there would be asserting the opposite of what
     * just happened. Reusing it did exactly that, and the symptom was the
     * editor refusing every stamped Word document on an installation.
     */
    private function parses(string $bytes): bool
    {
        return $this->inArchive($bytes, fn (ZipArchive $zip): bool => $this->partsParse($zip));
    }

    /** Do the three parts this class touches exist and parse? */
    private function partsParse(ZipArchive $zip): bool
    {
        foreach (['word/document.xml', 'word/_rels/document.xml.rels', '[Content_Types].xml'] as $part) {
            $xml = $zip->getFromName($part);

            if ($xml === false || simplexml_load_string($xml) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * Open these bytes as an archive, ask one question, and clean up.
     *
     * @param  callable(ZipArchive): bool  $question
     */
    private function inArchive(string $bytes, callable $question): bool
    {
        $path = tempnam(sys_get_temp_dir(), 'check');

        try {
            file_put_contents($path, $bytes);

            $zip = new ZipArchive;

            if ($zip->open($path) !== true) {
                return false;
            }

            $answer = $question($zip);
            $zip->close();

            return $answer;
        } catch (Throwable) {
            return false;
        } finally {
            @unlink($path);
        }
    }
}
