<?php

namespace App\Services\Documents;

use App\Support\EditorHtml;
use DOMDocument;
use DOMElement;
use PhpOffice\PhpWord\Element\AbstractContainer;
use PhpOffice\PhpWord\Element\Image;
use PhpOffice\PhpWord\Element\Link;
use PhpOffice\PhpWord\Element\ListItem;
use PhpOffice\PhpWord\Element\ListItemRun;
use PhpOffice\PhpWord\Element\PageBreak;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\Element\Text;
use PhpOffice\PhpWord\Element\TextBreak;
use PhpOffice\PhpWord\Element\TextRun;
use PhpOffice\PhpWord\Element\Title;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Shared\Html;
use PhpOffice\PhpWord\SimpleType\TblWidth;
use PhpOffice\PhpWord\Style;
use PhpOffice\PhpWord\Style\Font;
use PhpOffice\PhpWord\Style\Image as ImageStyle;
use PhpOffice\PhpWord\Style\ListItem as ListItemStyle;
use PhpOffice\PhpWord\Style\Numbering;
use PhpOffice\PhpWord\Style\Paragraph;
use PhpOffice\PhpWord\Style\Table as TableStyle;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * A `.docx` read as editable markup, and written back from it.
 *
 * ## There is no lossless round trip, and the design says so out loud
 *
 * OOXML is not HTML with different brackets. A Word document carries headers
 * and footers, section breaks, numbering definitions, revision marks, drawing
 * anchors, fields, content controls and a style hierarchy, none of which has an
 * HTML equivalent and none of which survives being represented as one. So this
 * class does not pretend to patch an existing document: **it reads a subset and
 * it writes a fresh document from that subset.** What the editor saves is a
 * clean re-write, not the original with edits applied.
 *
 * That is stated here, in the editor before the first keystroke, and in the
 * version note the commit writes — because the cost is invisible until somebody
 * opens the new version and finds the letterhead gone. The alternative designs
 * were worse in kind rather than in degree: a real patch means editing
 * `word/document.xml` in place, which is a word processor; and LibreOffice,
 * which could convert faithfully, is the dependency `QrLabelService` is on
 * record as unable to assume on these servers.
 *
 * ## One subset, stated once, in both directions
 *
 * `toHtml()` and `toDocx()` carry exactly the same vocabulary:
 * paragraphs with an alignment, six heading levels, bold, italic, underline,
 * strike-through, bulleted and numbered lists, links, tables and images.
 * `App\Support\EditorHtml` admits precisely that set and no more, which is the
 * property that matters: a tag the editor accepts but this cannot write is
 * formatting somebody applies, autosaves, and then loses on save — worse than
 * a toolbar that never offered it.
 *
 * PHPWord's own HTML writer is deliberately not used for the reading half. It
 * flattens a heading to `<p>` and a list to a run of `<p>`s, so a document
 * opened through it came back structurally poorer than the editor can
 * represent — and the structure it dropped is the structure `Html::addHtml()`
 * is perfectly able to write back. Walking the object model keeps both halves
 * agreeing about one subset instead of two.
 */
class WordDocumentConverter
{
    /** The extensions this class claims. Legacy OLE2 `.doc` is not one of them. */
    public const EXTENSIONS = ['docx'];

    /**
     * The picture formats a document may hold, and it is **PHPWord's** list
     * rather than this application's.
     *
     * `Image::checkImage()` accepts JPEG, GIF and PNG from a file and refuses
     * everything else, so these are the formats a commit can actually write.
     * Stating them anywhere else would be the same failure this class is built
     * around: a format the editor accepts and the writer cannot carry is a
     * picture somebody places, autosaves and then loses on save.
     *
     * WebP is the live absence and is worth naming, because it is in the
     * catalogue's image group and a person will try it: PHPWord cannot embed
     * one, so admitting it would mean an upload that works, a draft that shows
     * the picture, and a commit that refuses the whole document. SVG is out
     * for the reason it is out everywhere here — it is a document that can
     * carry script.
     */
    public const IMAGE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif'];

    /**
     * Which way up the paper is.
     *
     * A property of the *section* rather than of anything in the body, which
     * is why it is a parameter here and not something the markup could carry:
     * there is no element in the editor's vocabulary that means "the rest of
     * this document is landscape", and inventing one would be a mark in the
     * text standing for a page setting.
     */
    public const ORIENTATIONS = ['portrait', 'landscape'];

    /**
     * The sheet a document is written onto, in twips, portrait side up.
     *
     * The same reasoning as the orientation above — paper is a property of
     * the section — and the same consequence: it travels beside the markup
     * rather than in it. Stated **once**, here, in the unit Word stores, and
     * handed to the page in pixels by `choices()`: the editor draws a sheet
     * at this size, so two statements of it would be a canvas that disagrees
     * with the file it saves.
     *
     * Three sizes and not a width/height pair somebody types, because a
     * number in a box is a page size no reader's printer has.
     */
    public const PAPERS = [
        'letter' => ['label' => 'Letter', 'width' => 12240, 'height' => 15840],
        'a4' => ['label' => 'A4', 'width' => 11906, 'height' => 16838],
        // Folio, and "long bond" to every office in the country — 8.5 × 13in,
        // which is *not* Legal's 8.5 × 14 however often the two are offered
        // as one choice. An inch of paper is a line of text, so a document
        // written on one and printed on the other is a document whose last
        // line moves.
        'folio' => ['label' => 'Long', 'width' => 12240, 'height' => 18720],
        'legal' => ['label' => 'Legal', 'width' => 12240, 'height' => 20160],
    ];

    /** Twips to CSS pixels: 1440 to the inch against 96 to the inch. */
    public const TWIPS_PER_PX = 15;

    /**
     * A table fills the text column, stated in fiftieths of a percent —
     * which is how OOXML spells a percentage width.
     */
    private const TABLE_WIDTH_PCT = 100 * 50;

    /** Black, because a rule with no colour is one `docx-preview` drops. */
    private const TABLE_BORDER_COLOR = '000000';

    /** A real inch of margin, in pixels, either side of the text column. */
    private const MARGIN_PX = 96;

    /**
     * Letter for anything this does not recognise, including null.
     *
     * The fallback is a *size* rather than a refusal because this is the
     * writer: a draft carrying a paper name nobody offers must still save as
     * some real sheet, and the smallest ordinary one loses the least.
     */
    public static function paper(?string $value): string
    {
        return isset(self::PAPERS[(string) $value]) ? (string) $value : 'letter';
    }

    /**
     * The sheets offered, in the pixels the editor draws them at.
     *
     * Portrait side up: the page turns them itself, because the orientation
     * is a separate setting and swapping here would mean two places deciding
     * which way up the paper is.
     *
     * @return list<array{value: string, label: string, width: int, height: int}>
     */
    public static function choices(): array
    {
        $out = [];

        foreach (self::PAPERS as $value => $paper) {
            $out[] = [
                'value' => $value,
                'label' => $paper['label'],
                'width' => (int) round($paper['width'] / self::TWIPS_PER_PX),
                'height' => (int) round($paper['height'] / self::TWIPS_PER_PX),
            ];
        }

        return $out;
    }

    /**
     * The geometry still to be handed out, newest read first.
     *
     * State on the object for the length of one `toHtml()` call, because the
     * walk that consumes it is six methods deep and threading a queue through
     * every one of them would put an argument about pictures on the signature
     * of every method that handles a paragraph.
     *
     * @var list<array{width: int, height: int, wrap: string}>
     */
    private array $geometry = [];

    /**
     * Read a stored `.docx` as a body fragment.
     *
     * @throws RuntimeException when the bytes are not a readable OOXML document
     */
    public function toHtml(string $absolutePath): string
    {
        try {
            $document = IOFactory::load($absolutePath, 'Word2007');
        } catch (Throwable $e) {
            throw new RuntimeException('That Word document could not be read.', 0, $e);
        }

        /*
         * The geometry of every picture, read from the archive ourselves.
         *
         * **PHPWord's reader keeps none of it.** It calls `addImage()` with a
         * null style, so size, wrap and depth are all gone by the time the
         * object model reaches this class — which would mean a picture
         * resized or sent behind the text came back at its full size and
         * inline on the very next open. That is the silent-loss failure this
         * whole converter is arranged to avoid, so the one thing to do is
         * read it.
         */
        $this->geometry = $this->geometryIn($absolutePath);

        $target = new DOMDocument;
        $body = $target->createElement('div');
        $target->appendChild($body);

        foreach ($document->getSections() as $section) {
            /*
             * Sections are flattened deliberately. A section break carries page
             * geometry, headers and footers — none of which this subset holds —
             * so representing one would mean inventing a marker the editor
             * cannot show and the writer cannot honour.
             */
            $this->appendElements($section->getElements(), $body, $target);
        }

        $html = '';

        foreach ($body->childNodes as $child) {
            $html .= $target->saveHTML($child);
        }

        return trim($html);
    }

    /**
     * Write a body fragment as a `.docx` at `$destination`.
     *
     * The markup is expected to have been through `EditorHtml::sanitize()`
     * already — this is the writer, not a second gate — and
     * `DocumentEditor` is the one caller, so that order is kept in one place.
     *
     * @throws RuntimeException when the document cannot be built or written
     */
    public function toDocx(
        string $html,
        string $destination,
        string $orientation = 'portrait',
        string $paper = 'letter',
    ): void {
        /*
         * The writer escapes the text it writes, and it does not by default.
         *
         * **This was live data loss, and the worst-behaved kind: the save
         * reported success.** PHPWord interpolates a run's text straight into
         * `word/document.xml` unless this is on, so a single `&`, `<` or `>`
         * anywhere in a document produced a `.docx` whose main part was not
         * well-formed XML — Word calls that unreadable content, and reading it
         * back here yields *nothing*, so the next open showed an empty
         * document where somebody's work had been. "Finance & Admin" was
         * enough, which is to say it happened constantly.
         *
         * It is set here rather than in a service provider because this is the
         * one class in the application that writes a document from text a
         * person typed, and a setting whose reason lives three files away from
         * the code it protects is a setting somebody removes. It is global and
         * deliberately **not** restored afterwards: escaping output is correct
         * for every writer there is, and putting an incorrect value back is
         * the same bug waiting for a second caller.
         */
        Settings::setOutputEscapingEnabled(true);

        $word = new PhpWord;

        /*
         * The heading styles have to exist before `Html::addHtml()` meets an
         * `<h1>`: without them the writer emits a plain paragraph, and the
         * document that comes back out of `toHtml()` has lost every heading —
         * a round trip that quietly flattens what the editor was used to
         * build. The sizes are Word's own defaults rather than this
         * application's brand, because the artefact is a Word document that
         * will be opened in Word.
         */
        foreach ([1 => 16, 2 => 14, 3 => 13, 4 => 12, 5 => 11, 6 => 11] as $depth => $size) {
            $word->addTitleStyle($depth, ['bold' => true, 'size' => $size], ['spaceBefore' => 240, 'spaceAfter' => 120]);
        }

        $orientation = in_array($orientation, self::ORIENTATIONS, true) ? $orientation : 'portrait';
        $sheet = self::PAPERS[self::paper($paper)];

        /*
         * The orientation goes in **first**, and the order is load-bearing:
         * `Style\Section::setOrientation()` swaps the two sides itself, so a
         * size written after it stands and a size written before it is turned
         * over. Both are stated here, in the order for that one page, rather
         * than left to a side effect two libraries deep.
         */
        $section = $word->addSection([
            'orientation' => $orientation,
            'pageSizeW' => $orientation === 'landscape' ? $sheet['height'] : $sheet['width'],
            'pageSizeH' => $orientation === 'landscape' ? $sheet['width'] : $sheet['height'],
        ]);

        /*
         * A picture is bounded by the text column of *this* page, which is
         * the sheet in force less a real inch of margin either side — a
         * ceiling worked out from Letter portrait would hang a picture off a
         * landscape page's edge and shrink one on A4 for nothing.
         */
        $column = (int) round($section->getStyle()->getPageSizeW() / self::TWIPS_PER_PX) - (2 * self::MARGIN_PX);

        try {
            /*
             * One call per page, because `<hr>` is this editor's page break
             * and PHPWord's HTML parser has its own idea of what that tag is:
             * it reads an `<hr>` as a *horizontal rule* — a paragraph with a
             * bottom border — which would draw a line across the document and
             * start no new page at all. So the break never reaches it. The
             * fragment is cut at each one and `addPageBreak()` is written in
             * between, which is the construct Word itself uses.
             *
             * `$fullHTML: false` — a fragment, which is what the editor holds.
             * `$preserveWhiteSpace: false` so a pretty-printed fragment does
             * not become a document full of blank runs.
             */
            $prepared = $html === '' ? '<p></p>' : $this->forWriting($this->withPictureSizes($html, $column));

            foreach ($this->pagesOf($prepared) as $index => $page) {
                if ($index > 0) {
                    $section->addPageBreak();
                }

                if (trim($page) !== '') {
                    Html::addHtml($section, $page, false, false);
                }
            }

            /*
             * The layout of each picture, applied after the fact.
             *
             * `Html::addHtml()` reads `width` and `height` off an `<img>` and
             * nothing else about how a picture sits: its one layout input is
             * `float`, which it turns into a tight wrap, and there is no
             * spelling of "behind the text" it understands. So the wrap is
             * applied to the elements it produced instead — PHPWord's own
             * style object can express all four, and its writer emits them.
             */
            $this->applyImageLayout($section, $this->wrapsIn($html));

            /*
             * And the tables, for the same reason one step on: what
             * `Html::addHtml()` builds from `border="1"` is a border *size*
             * and no colour at all, and a width of `auto`.
             *
             * Word reads a missing border colour as `auto`, meaning black,
             * so the document opens correctly there — and `docx-preview`,
             * which is what draws a Word document in this application,
             * reads the attribute off the element and emits
             * `1.875pt solid null`. That is not a colour, so the rule is
             * dropped and the preview showed a plain table beside an editor
             * showing a ruled one. Stating the colour costs nothing in Word
             * and is the difference between the two screens agreeing and
             * not.
             *
             * The width is the same argument: the editor draws every table
             * across the text column, so a document written `auto` came
             * back laid out by its content — columns of different widths,
             * words hyphenated mid-table — which is a document that does
             * not look like the one that was edited.
             */
            $this->normaliseTables($section);

            /*
             * Nothing came out of a fragment that plainly had something in it.
             *
             * `addHtml()` cannot be trusted to complain: it parses with
             * `loadXML`, and libxml's answer to markup it dislikes is to
             * abandon the parse and return a document PHPWord then walks to
             * the end of, adding nothing — no exception, no warning this class
             * can catch. That has already shipped twice, once as a `<br>` and
             * once as an ampersand, and both times what reached the disk was a
             * valid, perfectly empty `.docx` written over somebody's work.
             *
             * So the invariant is asserted rather than reasoned about: a
             * fragment with text or a picture in it must produce at least one
             * element. A refusal costs one save; writing the empty document
             * costs the document, and the person is told it succeeded.
             */
            if ($section->countElements() === 0 && ! $this->isEmptyFragment($html)) {
                throw new RuntimeException('The document could not be read back after being written.');
            }
        } catch (Throwable $e) {
            throw new RuntimeException('These edits could not be written as a Word document.', 0, $e);
        }

        try {
            IOFactory::createWriter($word, 'Word2007')->save($destination);
        } catch (Throwable $e) {
            throw new RuntimeException('The new version could not be written to disk.', 0, $e);
        }

        $this->encloseLineBreaks($destination);
    }

    /**
     * Every table written across the text column, and ruled in a colour.
     *
     * Recursive, because a table can be inside a cell. A table with no
     * rules is left unruled — the subset carries the boolean, and inventing
     * a border here would be the editor's old lie written into the file
     * instead of merely onto the screen.
     */
    private function normaliseTables(AbstractContainer $container): void
    {
        foreach ($container->getElements() as $element) {
            if ($element instanceof AbstractContainer) {
                $this->normaliseTables($element);
            }

            if (! $element instanceof Table) {
                continue;
            }

            $style = $element->getStyle();

            if ($style instanceof TableStyle) {
                $style->setWidth(self::TABLE_WIDTH_PCT);
                $style->setUnit(TblWidth::PERCENT);

                if ($this->tableIsRuled($element)) {
                    $style->setBorderColor(self::TABLE_BORDER_COLOR);
                }
            }

            foreach ($element->getRows() as $row) {
                foreach ($row->getCells() as $cell) {
                    $this->normaliseTables($cell);
                }
            }
        }
    }

    /**
     * Every line break put inside a run, which is where OOXML keeps one.
     *
     * **This was silent loss, and the same shape as the two before it.**
     * PHPWord's writer emits a `TextBreak` inside a `TextRun` as a bare
     * `<w:br/>` sitting directly under `<w:p>`, beside the runs rather than
     * in one — and its own reader walks `w:br` only as a child of `w:r`, so
     * the break it had just written was invisible on the next open. The
     * effect in the editor was that a line break inside a paragraph survived
     * exactly until the document was saved and reopened, and then was gone,
     * with nothing reported.
     *
     * The replacement is a plain string one because the only `<w:br/>` with
     * no attributes in a document this class writes is that bare break: a
     * page break is `<w:br w:type="page"/>` and is already in a run, and the
     * writer never puts an attribute-less break inside one. It is done on the
     * saved file rather than on the object model because the object model is
     * right — it is the writer's spelling of it that is not.
     */
    private function encloseLineBreaks(string $destination): void
    {
        $zip = new ZipArchive;

        if ($zip->open($destination) !== true) {
            return;
        }

        $xml = $zip->getFromName('word/document.xml');

        if (! is_string($xml)) {
            $zip->close();

            return;
        }

        $enclosed = str_replace('<w:br/>', '<w:r><w:br/></w:r>', $xml);

        if ($enclosed !== $xml) {
            $zip->addFromString('word/document.xml', $enclosed);
        }

        $zip->close();
    }

    /**
     * Which way up the paper is in a stored document.
     *
     * Read from the first section, because the editor flattens sections and
     * writes one — a document that was two sections with two orientations is
     * one of the things the round trip does not keep, and saying so is the
     * page's job rather than this method's.
     */
    public function orientationOf(string $absolutePath): string
    {
        try {
            $sections = IOFactory::load($absolutePath, 'Word2007')->getSections();
        } catch (Throwable) {
            return 'portrait';
        }

        $orientation = ($sections[0] ?? null)?->getStyle()?->getOrientation();

        return in_array($orientation, self::ORIENTATIONS, true) ? $orientation : 'portrait';
    }

    /**
     * Which sheet a stored document is written on.
     *
     * Matched on the **long** side, so the answer does not depend on which
     * way up the paper is — that is the orientation's own question, asked
     * separately. A sheet nobody here offers reads as Letter rather than as a
     * refusal: the editor has to draw *some* page, and an unknown size drawn
     * as the commonest one is a page slightly the wrong shape where a refusal
     * would be a document that will not open.
     */
    public function paperOf(string $absolutePath): string
    {
        try {
            $sections = IOFactory::load($absolutePath, 'Word2007')->getSections();
        } catch (Throwable) {
            return 'letter';
        }

        $style = ($sections[0] ?? null)?->getStyle();

        if ($style === null) {
            return 'letter';
        }

        $long = max((float) $style->getPageSizeW(), (float) $style->getPageSizeH());

        foreach (self::PAPERS as $value => $paper) {
            /*
             * Within a tenth of an inch. A4 is 11,906 twips here and PHPWord's
             * own default is 16,837.795…, so an exact comparison would answer
             * "unknown" for the one size that is not a whole number of inches.
             */
            if (abs($long - $paper['height']) <= 144) {
                return $value;
            }
        }

        return 'letter';
    }

    /**
     * The fragment cut at each page break.
     *
     * A split and not a parse, because by here the markup has been through
     * `EditorHtml::sanitize()`, which admits `<hr>` only between blocks —
     * never inside a paragraph, a list or a table cell — so there is no
     * nesting for a split to shred. Greedy `[^>]*`, for the reason recorded
     * on `forWriting()`.
     *
     * @return list<string>
     */
    private function pagesOf(string $html): array
    {
        $pieces = preg_split('#<hr\b[^>]*>#i', $html);

        return $pieces === false ? [$html] : array_values($pieces);
    }

    /**
     * Every picture given a size, and none wider than the text column.
     *
     * **A picture with no size is written at its own pixel count**, which
     * PHPWord then emits as *points* — so a 1,919px screenshot became a
     * picture 26 inches wide, hanging off the page in Word and drawn far
     * outside the page in the browser's renderer, which reads as a save that
     * lost the picture. On screen it looked right the whole time, because the
     * canvas is CSS and CSS has `max-width`; a Word document has no such
     * thing, so the size has to be written down.
     *
     * The ceiling is the text column of the page in force — the sheet's own
     * width less an inch of margin either side, at 96dpi — and it is a **ceiling
     * rather than an override**: a picture somebody has sized themselves is
     * left exactly as it is, because the only pictures this touches are the
     * ones nobody chose a size for and the ones wider than any page could
     * show. The aspect ratio is kept, so nothing is ever squashed.
     *
     * Done over the DOM rather than with a pattern, for the reason the seam
     * below records: a `src` here is megabytes of base64, and a regex that
     * crosses one is a regex that fails on exactly the documents this is for.
     */
    private function withPictureSizes(string $html, int $column): string
    {
        if (stripos($html, '<img') === false) {
            return $html;
        }

        $document = new DOMDocument;

        libxml_use_internal_errors(true);
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8"?><div id="dms-root">'.$html.'</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD,
        );
        libxml_clear_errors();

        $root = $document->getElementById('dms-root');

        if (! $loaded || ! $root instanceof DOMElement) {
            return $html;
        }

        foreach (iterator_to_array($document->getElementsByTagName('img')) as $image) {
            $this->sizePicture($image, $column);
        }

        $out = '';

        foreach ($root->childNodes as $child) {
            $out .= $document->saveHTML($child);
        }

        return $out;
    }

    /** One picture's width and height, in pixels, bounded by the column. */
    private function sizePicture(DOMElement $image, int $column): void
    {
        $width = (int) $image->getAttribute('width');
        $height = (int) $image->getAttribute('height');

        if ($width <= 0 || $height <= 0) {
            [$width, $height] = $this->naturalSize($image->getAttribute('src'));
        }

        if ($width <= 0 || $height <= 0) {
            return;
        }

        if ($column > 0 && $width > $column) {
            $height = max(1, (int) round($height * ($column / $width)));
            $width = $column;
        }

        $image->setAttribute('width', (string) $width);
        $image->setAttribute('height', (string) $height);
    }

    /**
     * A `data:` picture's own dimensions, or zeroes.
     *
     * Only a data URI is measured, which is every picture that reaches this
     * class: `DocumentEditor::externalise()` has already turned the editor's
     * own URLs into bytes, and anything still carrying a URL is a picture
     * this document does not hold.
     *
     * @return array{0: int, 1: int}
     */
    private function naturalSize(string $src): array
    {
        if (! str_starts_with($src, 'data:image/')) {
            return [0, 0];
        }

        $comma = strpos($src, ',');
        $bytes = $comma === false ? false : base64_decode(substr($src, $comma + 1), true);
        $size = is_string($bytes) && $bytes !== '' ? @getimagesizefromstring($bytes) : false;

        return $size === false ? [0, 0] : [(int) $size[0], (int) $size[1]];
    }

    /**
     * Whether a fragment genuinely holds nothing a Word document could carry.
     *
     * Deliberately crude and deliberately generous: it exists only to tell
     * "the person cleared the document" apart from "the parser gave up", so
     * anything it is unsure about counts as content. Tags are dropped, the
     * entities a cleared document still carries are decoded, and what is left
     * is text — a picture is content on its own.
     */
    private function isEmptyFragment(string $html): bool
    {
        if (stripos($html, '<img') !== false) {
            return false;
        }

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('#\s+#u', ' ', $text) ?? '') === '';
    }

    /**
     * The two translations the writer needs, and why neither is in the
     * allowlist.
     *
     * **Strike-through.** PHPWord's HTML parser has no `<s>`: it reaches it
     * only as `text-decoration: line-through`. The editor still speaks `<s>`,
     * because that is what a browser's own editing commands produce and what
     * `toHtml()` emits — so the CSS spelling is applied here, at the seam,
     * rather than becoming the one `style` attribute `EditorHtml` has to carry
     * and every other reader of the column has to understand.
     *
     * **Void elements are closed**, and that one is not a nicety. `addHtml()`
     * parses the fragment with `DOMDocument::loadXML()`, so `<br>` and `<img>`
     * — which is exactly what `DOMDocument::saveHTML()` writes, because they
     * are void in HTML — are a tag mismatch in XML. libxml then abandons the
     * parse, PHPWord walks a null node, and `addHtml()` returns **having added
     * nothing**: no exception, no warning this class can catch, and a section
     * with zero elements. The `.docx` that came out of that was a valid,
     * perfectly empty document.
     *
     * That was live: a single line break anywhere in a document silently
     * replaced it with an empty one on save, and the editor's own test corpus
     * had no `<br>` in it. It is fixed here rather than in `EditorHtml`
     * because the column and the editor speak HTML — a `<br/>` round-tripping
     * through a browser's `innerHTML` comes back `<br>` on the next autosave
     * anyway — and this is the one seam where the vocabulary stops being HTML
     * and starts being XML.
     */
    private function forWriting(string $html): string
    {
        $html = str_replace(
            ['<s>', '</s>'],
            ['<span style="text-decoration: line-through">', '</span>'],
            $html
        );

        /*
         * `<br>` → `<br/>`, `<img src="…">` → `<img src="…"/>`, and an
         * already-closed one is left alone.
         *
         * **Greedy, and never lazy.** `[^>]*?/?>` backtracks across the whole
         * attribute list looking for the optional slash, and a picture's
         * `src` here is a `data:` URI of several megabytes — so on exactly
         * the documents that hold a picture it passed `pcre.backtrack_limit`,
         * `preg_replace` answered **null**, and the cast turned somebody's
         * document into an empty string. `[^>]` cannot cross the closing
         * bracket, so greedy is both correct and linear; the trailing slash
         * of an already-closed tag is trimmed off the capture instead of
         * being matched.
         */
        $closed = preg_replace_callback(
            '#<(br|img|hr)\b([^>]*)>#i',
            fn (array $m): string => '<'.$m[1].rtrim($m[2], '/ ').'/>',
            $html,
        );

        /*
         * A failed match is never silently an empty document. PCRE reports a
         * limit by returning null, which is the one answer this method must
         * not pass on — the guard in `toDocx()` would catch it, but it would
         * report "the parser gave up" for what is actually a bounded buffer,
         * and a caller that stopped asserting would write the empty file.
         */
        if ($closed === null) {
            throw new RuntimeException(
                'This document is too large for the editor to write back: '.preg_last_error_msg().'.'
            );
        }

        return $closed;
    }

    /**
     * The wrap each `<img>` in this fragment asks for, in document order.
     *
     * Order is the correspondence, and it is sound in both directions because
     * both sides walk the same document: `Html::addHtml()` adds images in the
     * order it meets them, and so does the walk in `applyImageLayout()`. The
     * alternative — matching on `src` — fails on the ordinary case of one
     * picture used twice at two sizes.
     *
     * @return list<string>
     */
    private function wrapsIn(string $html): array
    {
        preg_match_all('#<img\b[^>]*>#i', $html, $matches);

        return array_map(
            function (string $tag): string {
                preg_match('#\bdata-wrap="([a-z]+)"#i', $tag, $wrap);

                $value = strtolower($wrap[1] ?? '');

                return in_array($value, EditorHtml::IMAGE_WRAPS, true) ? $value : 'inline';
            },
            $matches[0],
        );
    }

    /**
     * Give each picture the layout its `<img>` asked for.
     *
     * Three of the four are a *floating* picture in OOXML — the text flows
     * around it, under it or over it — which means a position as well as a
     * wrap: a floating drawing with no anchor is one Word puts in the
     * top-left corner of the page. `inline` is left entirely alone, because
     * PHPWord's own default is an inline picture and writing the default
     * explicitly is a second statement of it.
     *
     * @param  list<string>  $wraps
     */
    private function applyImageLayout(AbstractContainer $container, array $wraps): void
    {
        $index = 0;

        $this->eachImage($container, function (Image $image) use ($wraps, &$index): void {
            $wrap = $wraps[$index++] ?? 'inline';

            if ($wrap === 'inline') {
                return;
            }

            $style = $image->getStyle();

            if (! $style instanceof ImageStyle) {
                return;
            }

            $style->setPos(ImageStyle::POS_RELATIVE);
            $style->setHPos(ImageStyle::POS_LEFT);
            $style->setHPosRelTo(ImageStyle::POS_RELTO_COLUMN);
            $style->setVPos(ImageStyle::POS_TOP);
            $style->setVPosRelTo(ImageStyle::POS_RELTO_LINE);

            /*
             * `square` is the wrap people mean by "wrap text": the text runs
             * around the picture's box. `behind` and `front` are the two that
             * take the picture *out* of the flow entirely, which PHPWord
             * writes as a wrap of none plus a z-index on either side of the
             * text — so they are one case with two depths rather than two
             * cases.
             */
            $style->setWrap(match ($wrap) {
                'square' => ImageStyle::WRAP_SQUARE,
                'behind' => ImageStyle::WRAP_BEHIND,
                default => ImageStyle::WRAP_INFRONT,
            });
        });
    }

    /**
     * Every picture under this container, in document order.
     *
     * Recursive, because a picture lives inside a text run, and a text run
     * can be inside a list item or a table cell. A table is not an
     * `AbstractContainer` — it holds rows, which hold cells, which are — so
     * it is walked explicitly rather than being quietly skipped.
     *
     * @param  callable(Image): void  $visit
     */
    private function eachImage(mixed $container, callable $visit): void
    {
        if ($container instanceof Image) {
            $visit($container);

            return;
        }

        if ($container instanceof Table) {
            foreach ($container->getRows() as $row) {
                foreach ($row->getCells() as $cell) {
                    $this->eachImage($cell, $visit);
                }
            }

            return;
        }

        if ($container instanceof AbstractContainer) {
            foreach ($container->getElements() as $element) {
                $this->eachImage($element, $visit);
            }
        }
    }

    /**
     * @param  array<int, mixed>  $elements
     */
    private function appendElements(array $elements, DOMElement $into, DOMDocument $target): void
    {
        /*
         * List items arrive as a flat run of siblings carrying a depth, which
         * is how OOXML stores them — the `<ul>` is a reading of the run, not a
         * thing in the file. So the run is buffered and converted when it
         * ends; emitting one list per item is what PHPWord's own HTML writer
         * does, and it is why a three-item list came back as three paragraphs.
         *
         * A run also ends when the *numbering* changes, which is the only
         * thing separating a bulleted list from the numbered one directly
         * beneath it: both are flat siblings, and grouping on "is a list item"
         * alone merged the two into one `<ul>`.
         *
         * @var list<array{depth: int, element: ListItem|ListItemRun}> $pending
         */
        $pending = [];
        $numbering = null;

        /*
         * The second half of a page break, which the reader hands back twice.
         *
         * A page break is a `PageBreak` element followed by the paragraph it
         * was read out of — and that paragraph, in a document this editor
         * wrote, holds nothing but the break itself. Appending it as well
         * would put an empty paragraph after every page break, one more on
         * each save, so it is dropped where it is exactly that and nothing
         * else. A page break typed into a paragraph of text in Word keeps its
         * text, since this only swallows a paragraph that is one bare break.
         */
        $swallow = false;

        foreach ($elements as $element) {
            if ($swallow) {
                $swallow = false;

                if ($this->isLoneBreak($element)) {
                    continue;
                }
            }

            if ($element instanceof PageBreak) {
                $swallow = true;
            }

            if ($element instanceof ListItem || $element instanceof ListItemRun) {
                $style = $this->numberingOf($element);

                if ($pending !== [] && $style !== $numbering) {
                    $this->appendList($pending, $into, $target);
                    $pending = [];
                }

                $numbering = $style;
                $pending[] = ['depth' => (int) $element->getDepth(), 'element' => $element];

                continue;
            }

            if ($pending !== []) {
                $this->appendList($pending, $into, $target);
                $pending = [];
            }

            $this->appendBlock($element, $into, $target);
        }

        if ($pending !== []) {
            $this->appendList($pending, $into, $target);
        }
    }

    /** A paragraph holding one break and nothing else. */
    private function isLoneBreak(mixed $element): bool
    {
        if (! $element instanceof TextRun) {
            return false;
        }

        $children = $element->getElements();

        return count($children) === 1 && $children[0] instanceof TextBreak;
    }

    private function appendBlock(mixed $element, DOMElement $into, DOMDocument $target): void
    {
        /*
         * `Title` before `TextRun`, because a heading *is* a text run with a
         * style name and the reader hands it back as the more specific class.
         * Reversed, every heading in every document would read as a paragraph.
         */
        if ($element instanceof Title) {
            // Word's own "Title" style reads as depth 0; the editor's top
            // level is `h1`, so both land there rather than inventing an
            // `h0` nothing can represent.
            $heading = $target->createElement('h'.min(max((int) $element->getDepth(), 1), 6));

            /*
             * A title's text is a bare string when the heading is plain and a
             * `TextRun` when something inside it is marked, and the reader
             * chooses between the two. Handling only the run — which is what a
             * single `appendInline()` call does — silently dropped every plain
             * heading in the document.
             */
            $text = $element->getText();

            if (is_string($text)) {
                $this->appendText($text, null, $heading, $target);
            } else {
                $this->appendInline($text, $heading, $target);
            }

            $this->appendIfFilled($heading, $into);

            return;
        }

        /*
         * A page break, which the reader states outright.
         *
         * `Document::readWPNode()` looks for `w:r/w:br[@w:type="page"]` and
         * adds a `PageBreak` **beside** the paragraph it read it from — so a
         * page break always arrives as two elements, this one and then the
         * paragraph itself, whose own run holds a `TextBreak` the reader could
         * not tell from a line break. `appendElements()` is what swallows that
         * second half; here there is nothing to infer.
         *
         * It recognises a break written by this editor and one typed in Word
         * alike, because both are the same construct in the file.
         */
        if ($element instanceof PageBreak) {
            $into->appendChild($target->createElement('hr'));

            return;
        }

        if ($element instanceof TextRun || $element instanceof Text) {
            $paragraph = $target->createElement('p');
            $this->applyAlignment($element, $paragraph);
            $this->appendInline($element, $paragraph, $target);

            // An empty paragraph is kept: a blank line between two blocks is
            // somebody's spacing, and dropping it closes up a document that
            // was laid out on purpose.
            $into->appendChild($paragraph);

            return;
        }

        if ($element instanceof TextBreak) {
            $into->appendChild($target->createElement('p'));

            return;
        }

        if ($element instanceof Table) {
            $this->appendTable($element, $into, $target);

            return;
        }

        if ($element instanceof Image) {
            // A picture sitting directly in the section rather than inside a
            // run — which is how a `.docx` stores one that is alone on its
            // line. Given a paragraph of its own, so the editor's surface has
            // somewhere to put the caret beside it.
            $image = $this->imageElement($element, $target);

            if ($image !== null) {
                $paragraph = $target->createElement('p');
                $paragraph->appendChild($image);
                $into->appendChild($paragraph);
            }

            return;
        }

        /*
         * Everything else — a chart, a text box, a field, a footnote — is
         * skipped rather than approximated. A placeholder paragraph saying
         * "[chart]" would be written back into the document as that literal
         * text, which is worse than the chart being left behind in the version
         * that still holds it. The editor states this before the first edit.
         */
    }

    /**
     * A picture, as a `data:` URI.
     *
     * **The converter's whole vocabulary for an image is the data URI, and
     * that is deliberate.** It knows nothing about this application's storage,
     * its routes or its models — the same property that lets it be tested
     * against a `.docx` and a string with no database at all — and the data
     * URI is the one representation of a picture that is self-contained in
     * both directions: PHPWord writes one back out (see `Html::parseImage()`),
     * and reading one needs nothing but the archive.
     *
     * It is `DocumentEditor` that turns these into stored images and URLs
     * before the markup reaches a column or a browser, and turns them back on
     * the way out, because that is the class that knows what a `File` is. A
     * data URI therefore exists only inside one call, which is exactly the
     * lifetime the old refusal to hold megabytes of base64 was asking for.
     *
     * Null for a picture PHPWord cannot read the bytes of — a linked image, a
     * part missing from the archive — which is skipped like anything else this
     * cannot represent, rather than written as a broken `<img>`.
     */
    private function imageElement(Image $image, DOMDocument $target): ?DOMElement
    {
        $data = $image->getImageStringData(true);
        $mime = (string) $image->getImageType();

        if (! is_string($data) || $data === '' || $mime === '') {
            return null;
        }

        $element = $target->createElement('img');
        $element->setAttribute('src', 'data:'.$mime.';base64,'.$data);

        // In document order, which is the same order the archive was read in
        // — see `geometryIn()`. A picture with nothing recorded against it
        // simply carries no size and no wrap, which is the honest default.
        $spec = array_shift($this->geometry);

        if (($spec['width'] ?? 0) > 0) {
            $element->setAttribute('width', (string) $spec['width']);
        }

        if (($spec['height'] ?? 0) > 0) {
            $element->setAttribute('height', (string) $spec['height']);
        }

        if (($spec['wrap'] ?? 'inline') !== 'inline') {
            $element->setAttribute('data-wrap', $spec['wrap']);
        }

        return $element;
    }

    /**
     * Every picture's size and wrap, in document order.
     *
     * Read out of `word/document.xml` directly, because PHPWord's reader
     * discards all of it. Two shapes, and a document may hold both: the
     * **DrawingML** `<w:drawing>` that Word writes, and the legacy **VML**
     * `<w:pict>` that PHPWord's own writer emits — so a document this
     * application saved and one somebody sent in are read by the same pass.
     *
     * Order is the correspondence, matching `applyImageLayout()` on the other
     * side: both walk one document, and both see its pictures in the order
     * they appear. Matching on the media part instead was the alternative and
     * it is worse for the ordinary case — one picture placed twice at two
     * sizes shares a part.
     *
     * @return list<array{width: int, height: int, wrap: string}>
     */
    private function geometryIn(string $absolutePath): array
    {
        $xml = $this->documentPartOf($absolutePath);

        if ($xml === null) {
            return [];
        }

        preg_match_all('#<w:drawing\b.*?</w:drawing>|<w:pict\b.*?</w:pict>#s', $xml, $matches);

        return array_map(
            fn (string $fragment): array => str_starts_with($fragment, '<w:drawing')
                ? $this->drawingGeometry($fragment)
                : $this->pictGeometry($fragment),
            $matches[0],
        );
    }

    /** `word/document.xml` out of the package, or null if it is not one. */
    private function documentPartOf(string $absolutePath): ?string
    {
        $zip = new ZipArchive;

        if ($zip->open($absolutePath) !== true) {
            return null;
        }

        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        return is_string($xml) ? $xml : null;
    }

    /**
     * A modern drawing: an extent in EMUs, and an anchor that says how the
     * text behaves around it.
     *
     * `wp:inline` is the picture in the line of text. `wp:anchor` is a
     * floating one, and the two bits that matter are `behindDoc` and whether
     * there is a wrap at all: no wrap and behind is "behind text", no wrap and
     * in front is "in front of text", and any of the four wrap elements is the
     * one the editor calls `square`.
     *
     * @return array{width: int, height: int, wrap: string}
     */
    private function drawingGeometry(string $fragment): array
    {
        preg_match('#<wp:extent\b[^>]*\bcx="(\d+)"[^>]*\bcy="(\d+)"#', $fragment, $extent);

        $wrap = 'inline';

        if (str_contains($fragment, '<wp:anchor')) {
            $behind = preg_match('#<wp:anchor\b[^>]*\bbehindDoc="(?:1|true)"#', $fragment) === 1;

            $wrap = preg_match('#<wp:wrap(?:Square|Tight|Through|TopAndBottom)\b#', $fragment) === 1
                ? 'square'
                : ($behind ? 'behind' : 'front');
        }

        return [
            'width' => $this->emuToPixels($extent[1] ?? '0'),
            'height' => $this->emuToPixels($extent[2] ?? '0'),
            'wrap' => $wrap,
        ];
    }

    /**
     * A legacy VML shape: a CSS-ish style string and a `w10:wrap`.
     *
     * This is what PHPWord's own writer emits, so it is the shape every
     * document saved from this editor carries — reading it is what makes a
     * resize survive the second open rather than only the first save.
     *
     * @return array{width: int, height: int, wrap: string}
     */
    private function pictGeometry(string $fragment): array
    {
        preg_match('#<v:shape\b[^>]*\bstyle="([^"]*)"#', $fragment, $shape);

        $style = $shape[1] ?? '';

        preg_match('#\bwidth\s*:\s*([0-9.]+)\s*([a-z%]*)#i', $style, $width);
        preg_match('#\bheight\s*:\s*([0-9.]+)\s*([a-z%]*)#i', $style, $height);
        preg_match('#\bz-index\s*:\s*(-?[0-9]+)#i', $style, $depth);

        /*
         * **`w10:wrap type="inline"` is written on every picture PHPWord
         * emits, floating or not**, so its mere presence says nothing — and
         * reading it as "this is floating" made every ordinary inline picture
         * come back as "in front of text" on the second open. The type is the
         * answer, and the depth and the positioning only settle the two cases
         * it does not name.
         */
        $positioned = preg_match('#\bposition\s*:\s*(absolute|relative)#i', $style) === 1;
        $depth = (int) ($depth[1] ?? 0);

        $wrap = match (true) {
            preg_match('#<w10:wrap\b[^>]*\btype="inline"#i', $fragment) === 1 => 'inline',
            preg_match('#<w10:wrap\b[^>]*\btype="(square|tight|through|topAndBottom)"#i', $fragment) === 1 => 'square',
            $depth < 0 => 'behind',
            $positioned || $depth > 0 => 'front',
            default => 'inline',
        };

        return [
            'width' => $this->cssToPixels($width[1] ?? '0', $width[2] ?? ''),
            'height' => $this->cssToPixels($height[1] ?? '0', $height[2] ?? ''),
            'wrap' => $wrap,
        ];
    }

    /** 914,400 EMUs to the inch, 96 pixels to the inch. */
    private function emuToPixels(string $emu): int
    {
        return (int) round(((float) $emu) / 9525);
    }

    /** A VML length, in whatever unit it was written with. */
    private function cssToPixels(string $value, string $unit): int
    {
        $value = (float) $value;

        return (int) round(match (strtolower($unit)) {
            'pt', '' => $value * (96 / 72),
            'in' => $value * 96,
            'cm' => $value * (96 / 2.54),
            'mm' => $value * (96 / 25.4),
            'pc' => $value * 16,
            default => $value,
        });
    }

    /**
     * @param  list<array{depth: int, element: ListItem|ListItemRun}>  $items
     */
    private function appendList(array $items, DOMElement $into, DOMDocument $target): void
    {
        $tag = $this->isNumbered($items[0]['element']) ? 'ol' : 'ul';
        $list = $target->createElement($tag);
        $stack = [0 => $list];

        foreach ($items as $item) {
            $depth = max(0, $item['depth']);

            // Nested deeper than the last item: the sub-list hangs off the
            // item above it, which is where HTML puts a nested list and where
            // `Html::addHtml()` reads one back from.
            while (! isset($stack[$depth])) {
                $parent = $stack[$depth - 1] ?? $list;
                $host = $parent->lastChild instanceof DOMElement && $parent->lastChild->nodeName === 'li'
                    ? $parent->lastChild
                    : $parent->appendChild($target->createElement('li'));

                $nested = $target->createElement($tag);
                $host->appendChild($nested);
                $stack[$depth] = $nested;
            }

            // Back out to a shallower depth: everything deeper is closed.
            foreach (array_keys($stack) as $open) {
                if ($open > $depth) {
                    unset($stack[$open]);
                }
            }

            $li = $target->createElement('li');
            $this->appendInline($item['element'], $li, $target);
            $stack[$depth]->appendChild($li);
        }

        $this->appendIfFilled($list, $into);
    }

    private function appendTable(Table $table, DOMElement $into, DOMDocument $target): void
    {
        $element = $target->createElement('table');

        /*
         * Ruled or not, which is the one thing about a table's appearance
         * that survives both ways. PHPWord's reader hands back a
         * `Style\Table` carrying the border sizes it found in
         * `w:tblBorders`, and its HTML parser writes that part back from
         * `border="1"` and from nothing else — a CSS `border` on the element
         * is read and silently dropped. Without this the editor's own
         * stylesheet drew rules on every table while the saved document had
         * none, so a document came back out of a save looking unlike the one
         * that went in, which is the single property this subset exists to
         * keep.
         */
        if ($this->tableIsRuled($table)) {
            $element->setAttribute('border', '1');
        }

        foreach ($table->getRows() as $row) {
            $tr = $target->createElement('tr');

            foreach ($row->getCells() as $cell) {
                $td = $target->createElement('td');

                $span = (int) ($cell->getStyle()?->getGridSpan() ?? 0);

                if ($span > 1) {
                    $td->setAttribute('colspan', (string) $span);
                }

                // A cell is a container of blocks, so it recurses through the
                // same walk — a table holding a list or a nested table is
                // ordinary in an office document.
                $this->appendElements($cell->getElements(), $td, $target);
                $tr->appendChild($td);
            }

            $element->appendChild($tr);
        }

        $this->appendIfFilled($element, $into);
    }

    /**
     * Does this table carry rules of any kind?
     *
     * Any one of the six is enough. A table ruled only on the outside and
     * one ruled throughout are both ruled, and the subset holds one answer
     * for both — asking for all six would read a document with an outline
     * and no inside lines as unruled, and save it that way.
     */
    private function tableIsRuled(Table $table): bool
    {
        $style = $table->getStyle();

        if (! $style instanceof TableStyle) {
            return false;
        }

        foreach ([
            $style->getBorderTopSize(),
            $style->getBorderBottomSize(),
            $style->getBorderLeftSize(),
            $style->getBorderRightSize(),
            $style->getBorderInsideHSize(),
            $style->getBorderInsideVSize(),
        ] as $size) {
            if ((int) $size > 0) {
                return true;
            }
        }

        return false;
    }

    /** The text of a run, with its marks, into `$into`. */
    private function appendInline(mixed $element, DOMElement $into, DOMDocument $target): void
    {
        if ($element instanceof Text) {
            $this->appendText($element->getText(), $element->getFontStyle(), $into, $target);

            return;
        }

        if ($element instanceof Link) {
            $anchor = $target->createElement('a');
            $anchor->setAttribute('href', (string) $element->getSource());
            $this->appendText($element->getText() ?: $element->getSource(), $element->getFontStyle(), $anchor, $target);
            $into->appendChild($anchor);

            return;
        }

        if ($element instanceof TextBreak) {
            $into->appendChild($target->createElement('br'));

            return;
        }

        /*
         * A picture inside a run, which is how a `.docx` stores an inline one
         * — and how PHPWord hands back *every* image in an ordinary document,
         * because a paragraph is a `TextRun` and the image is one of its
         * children. Handling it only as a block was the first attempt and read
         * every picture in every document as nothing at all.
         */
        if ($element instanceof Image) {
            $image = $this->imageElement($element, $target);

            if ($image !== null) {
                $into->appendChild($image);
            }

            return;
        }

        if ($element instanceof AbstractContainer) {
            foreach ($element->getElements() as $child) {
                $this->appendInline($child, $into, $target);
            }
        }
    }

    /**
     * One span of text, wrapped in whichever marks its font style carries.
     *
     * Nested rather than merged into one element, so `strong` inside `em`
     * round-trips through `Html::addHtml()` — which reads marks the same way.
     */
    private function appendText(mixed $text, mixed $font, DOMElement $into, DOMDocument $target): void
    {
        /*
         * Decoded here, because PHPWord's Word2007 reader does not.
         *
         * It hands back the *raw* characters of `<w:t>`, so a correctly
         * escaped document — which is now every document this class writes,
         * and every document Word writes — comes back with `&amp;` as four
         * characters rather than one. Left alone, that is a round trip that
         * grows: `&` becomes `&amp;` on screen, then `&amp;amp;` on the next
         * edit, and a document that is merely wrong after one save is
         * unreadable after five.
         *
         * This is the one place text leaves a PHPWord element, which is why
         * the decode is here and not at each of the three callers. `ENT_HTML5`
         * because a document written anywhere else may carry any named entity
         * HTML knows, not only the five XML predefines.
         */
        $text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if ($text === '') {
            return;
        }

        $host = $into;

        /*
         * The typography, outermost, as one span.
         *
         * Outside the marks rather than inside them because it is the span
         * that may carry three properties at once: nesting it innermost would
         * mean a `<strong>` holding a span holding the text, which is the same
         * document and one element more on every round trip.
         */
        $typography = $this->typographyOf($font);

        if ($typography !== null) {
            $wrapper = $target->createElement('span');
            $wrapper->setAttribute('style', $typography);
            $host->appendChild($wrapper);
            $host = $wrapper;
        }

        foreach ($this->marksOf($font) as $mark) {
            $wrapper = $target->createElement($mark);
            $host->appendChild($wrapper);
            $host = $wrapper;
        }

        $host->appendChild($target->createTextNode($text));
    }

    /** @return list<string> */
    private function marksOf(mixed $font): array
    {
        if (! $font instanceof Font) {
            return [];
        }

        $marks = [];

        if ($font->isBold()) {
            $marks[] = 'strong';
        }

        if ($font->isItalic()) {
            $marks[] = 'em';
        }

        // Word has a dozen underline kinds and HTML has one. `none` is the
        // reader's own default for "not underlined", so anything else is.
        if (! in_array((string) $font->getUnderline(), ['', Font::UNDERLINE_NONE], true)) {
            $marks[] = 'u';
        }

        if ($font->isStrikethrough() || $font->isDoubleStrikethrough()) {
            $marks[] = 's';
        }

        // Word stores these as one `w:vertAlign`, so they are mutually
        // exclusive in the document and the order here cannot matter.
        if ($font->isSuperScript()) {
            $marks[] = 'sup';
        }

        if ($font->isSubScript()) {
            $marks[] = 'sub';
        }

        return $marks;
    }

    /**
     * The typeface, size, colour and small capitals of a run, as the one
     * declaration `EditorHtml` admits.
     *
     * Each of the four is read back out of a written document, which is the
     * test every property here had to pass — PHPWord writes highlighting,
     * line height and letter spacing and its reader loses all three, so
     * emitting them would be formatting that appears once and is gone on the
     * next save.
     *
     * The typeface is checked against `EditorHtml::FONT_FAMILIES` rather than
     * passed through, because that list is **the** statement of which faces
     * this subset carries: a face emitted here and refused there is a
     * document that looks one way when it is opened and another way after the
     * first autosave, which is worse than a document that never claimed it.
     */
    private function typographyOf(mixed $font): ?string
    {
        if (! $font instanceof Font) {
            return null;
        }

        $declarations = [];
        $name = trim((string) $font->getName());

        foreach (EditorHtml::FONT_FAMILIES as $family) {
            if (strcasecmp($family, $name) === 0) {
                $declarations[] = 'font-family: '.$family;

                break;
            }
        }

        $size = (float) $font->getSize();

        if ($size > 0) {
            $declarations[] = 'font-size: '.(int) round($size).'pt';
        }

        // Six hex digits or nothing: Word also stores `auto` and theme names
        // here, and neither is a colour this editor could show or send back.
        if (preg_match('/^#?([0-9a-f]{6})$/i', trim((string) $font->getColor()), $matches) === 1) {
            $declarations[] = 'color: #'.strtolower($matches[1]);
        }

        if ($font->isSmallCaps()) {
            $declarations[] = 'font-variant: small-caps';
        }

        return $declarations === [] ? null : implode('; ', $declarations);
    }

    private function applyAlignment(mixed $element, DOMElement $paragraph): void
    {
        if (! method_exists($element, 'getParagraphStyle')) {
            return;
        }

        $style = $element->getParagraphStyle();
        $alignment = $style instanceof Paragraph ? (string) $style->getAlignment() : '';

        // `both` is OOXML's word for justified; `start`/`end` are the
        // direction-aware pair, mapped to the two the editor offers.
        $alignment = match ($alignment) {
            'both' => 'justify',
            'start' => 'left',
            'end' => 'right',
            default => $alignment,
        };

        if (in_array($alignment, ['center', 'right', 'justify'], true)) {
            $paragraph->setAttribute('align', $alignment);
        }
    }

    /**
     * Which numbering definition this item belongs to, as a name.
     *
     * Two adjacent lists are two numbering definitions and nothing else — the
     * items themselves are flat siblings in the file — so this is both how a
     * `<ul>` is told from the `<ol>` under it and where one run of items ends.
     */
    private function numberingOf(ListItem|ListItemRun $item): ?string
    {
        $style = $item->getStyle();

        return $style instanceof ListItemStyle ? $style->getNumStyle() : null;
    }

    /**
     * Is this list numbered rather than bulleted?
     *
     * Read from the numbering definition's own first level, which is the only
     * place the answer is recorded: `ListItem::getListType()` is the *writing*
     * side's vocabulary and comes back null from the reader. A definition that
     * cannot be found is a bullet, which is both the common case and the
     * harmless guess.
     */
    private function isNumbered(ListItem|ListItemRun $item): bool
    {
        $name = $this->numberingOf($item);

        if ($name === null) {
            return false;
        }

        $style = Style::getStyle($name);

        if (! $style instanceof Numbering) {
            return false;
        }

        $levels = $style->getLevels();
        $format = isset($levels[0]) ? (string) $levels[0]->getFormat() : '';

        return $format !== '' && $format !== 'bullet' && $format !== 'none';
    }

    private function appendIfFilled(DOMElement $element, DOMElement $into): void
    {
        if ($element->hasChildNodes()) {
            $into->appendChild($element);
        }
    }
}
