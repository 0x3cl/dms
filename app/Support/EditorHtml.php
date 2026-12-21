<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * The one shape of markup the document editor is allowed to hold.
 *
 * ## Why there is a sanitiser here at all
 *
 * Everywhere else in this application escaping is a *property of the
 * mechanism* rather than a pass over the output: a spreadsheet's cells are
 * read as data and rendered by Vue's own interpolation, Markdown is shown in a
 * `<pre>` rather than parsed, and `OfficeRenderer` deliberately stopped
 * inserting a sheet as markup. A rich-text editor cannot be built that way.
 * Bold, a heading and a table *are* markup; there is no representation of them
 * that is inert.
 *
 * So the defence is moved to the one place it can be made once: **content is
 * cleaned where it enters, never where it is drawn.** Every write — each
 * autosave of a draft and the commit that becomes a version — passes through
 * here, which means what is in the column is already safe and no reader has to
 * remember to be careful. A sanitiser on the render side is the other
 * arrangement, and it fails the first time somebody adds a second reader.
 *
 * ## Why an allowlist, and why this one
 *
 * Nothing is stripped by pattern and nothing is matched by regular
 * expression. The markup is parsed into a document, walked, and rebuilt from
 * the tags and attributes named below; anything not named is unwrapped — its
 * children are kept, its element is dropped — so a `<div>` full of paragraphs
 * loses the div and keeps the paragraphs, and a `<script>` loses everything,
 * because its contents are not children a reader wants.
 *
 * The list is exactly the subset `WordDocumentConverter` can carry **both
 * ways**. That is the real constraint: a tag the editor accepts but the
 * converter cannot write is formatting somebody applies, autosaves, and then
 * silently loses the moment they save a version — which is worse than a
 * toolbar that never offered it. An image is in the set, and the shape of
 * `src` it may carry is the whole of how; see `IMAGE_SRC` below.
 */
final class EditorHtml
{
    /**
     * The tags kept, each with the attributes it may carry.
     *
     * A tag whose list is empty keeps no attributes at all, which is most of
     * them: `class` and `id` are presentation this editor does not own, and
     * `style` is a whole language of its own — the one thing worth carrying
     * out of it, a paragraph's alignment, is admitted as a value rather than
     * as a string (see `alignmentOf()`).
     */
    private const ALLOWED = [
        'p' => ['align'],
        'h1' => ['align'],
        'h2' => ['align'],
        'h3' => ['align'],
        'h4' => ['align'],
        'h5' => ['align'],
        'h6' => ['align'],
        'strong' => [],
        'em' => [],
        'u' => [],
        's' => [],
        'sup' => [],
        'sub' => [],
        /*
         * Typeface, size and colour, which are the three things an office
         * document says about its text that bold and italic do not.
         *
         * The one `style` attribute in this allowlist, and it is admitted as
         * **values re-serialised** rather than as a string carried through:
         * `typographyOf()` parses each of the four properties, refuses what it
         * cannot name, and writes the attribute out again from what survived.
         * So nothing arbitrary reaches the column — the alternative is a CSS
         * parser's whole attack surface for the sake of three dropdowns — and
         * the rule is the same one `alignmentOf()` follows one line up.
         *
         * A `<span>` is the carrier because that is what every browser's own
         * editing commands produce for these, and because the properties are
         * *inline*: half a sentence may be in another typeface.
         */
        'span' => ['style'],
        'br' => [],
        /*
         * A page break, which is the one thing in this list that is not
         * formatting: it is a decision about where the paper ends.
         *
         * `<hr>` carries it because the editor has to draw something between
         * two pages and a browser's own editing commands produce this tag for
         * a divider — but what it *means* here is a break, which is why
         * `WordDocumentConverter` cuts the fragment at each one and writes
         * `addPageBreak()` rather than letting PHPWord read it as a rule.
         */
        'hr' => [],
        'ul' => [],
        'ol' => [],
        'li' => [],
        'a' => ['href'],
        'table' => ['border'],
        'tr' => [],
        'td' => ['colspan'],
        /*
         * A picture, with the two things Word lets somebody decide about one:
         * **how big** and **how the text behaves around it**.
         *
         * Both are carried as attributes rather than as a `style`, because
         * both have to survive a `.docx` and come back — `width`/`height` are
         * what `Html::addHtml()` reads, and `data-wrap` is read by this
         * application's own pass over the written document. Anything that
         * cannot make that round trip is not offered at all, which is the one
         * rule this allowlist exists to hold.
         */
        'img' => ['src', 'width', 'height', 'data-wrap'],
    ];

    /**
     * Tags whose *contents* go with them.
     *
     * Unwrapping is the right default — a stray `<div>` or `<font>` is a
     * wrapper around text somebody typed — but it is exactly wrong for these:
     * the text inside a `<script>` or a `<style>` is code, and keeping it
     * would turn a dropped tag into a visible paragraph of JavaScript.
     */
    private const DISCARDED = ['script', 'style', 'iframe', 'object', 'embed', 'noscript', 'template', 'svg'];

    /** Tags that may be written with no children. Everything else empty is dropped. */
    private const VOID_OR_EMPTY_OK = ['br', 'td', 'th', 'tr', 'p', 'img', 'hr'];

    /**
     * Synonyms, normalised on the way in.
     *
     * A browser's own `document.execCommand` still emits `<b>` and `<i>`, and
     * a paste from Word brings `<div>`-per-paragraph. Mapping them is what
     * makes the allowlist a statement about *meaning* rather than about which
     * editor produced the markup.
     */
    private const RENAMED = [
        'b' => 'strong',
        'i' => 'em',
        'strike' => 's',
        'del' => 's',
        'ins' => 'u',
        'h7' => 'h6',
        /*
         * A header cell is a cell. `WordDocumentConverter` can write a `<th>`
         * — PHPWord treats it as a cell — but reads every cell back as a
         * `<td>`, so admitting `th` would mean a table that quietly changed
         * shape each time it was saved. `thead` and `tbody` are not renamed
         * but unwrapped, which keeps their rows and drops only the grouping.
         */
        'th' => 'td',
        /*
         * `<font>` is what `execCommand('fontName')` still emits in some
         * browsers, with the typeface in a `face` attribute rather than in a
         * style. Renaming it to a `<span>` is what lets one reader —
         * `typographyOf()` — answer for both spellings.
         */
        'font' => 'span',
    ];

    /**
     * Wrappers that stand in for a paragraph, when they hold one.
     *
     * A paste from Word gives one `<div>` per paragraph and a browser's own
     * editing commands produce `<section>`s nobody asked for, so unwrapping
     * them outright would run a whole document together into one block.
     * Renaming them outright is the other failure: a `<div>` wrapping three
     * paragraphs becomes `<p><p>…</p></p>`, which no browser will keep and
     * which `Html::addHtml` writes as an empty paragraph.
     *
     * So the rule is read off the children: a wrapper holding block content is
     * unwrapped, and one holding only text and inline marks becomes the
     * paragraph it was standing in for. See `blockifyOrUnwrap()`.
     */
    private const PARAGRAPH_WRAPPERS = ['div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'pre'];

    /** What may not sit inside a paragraph. */
    private const BLOCKS = [
        'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li',
        'blockquote', 'table', 'thead', 'tbody', 'tr', 'th', 'td',
        'div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'pre',
    ];

    /** The only alignments a paragraph may carry, because they are the ones a `.docx` can. */
    private const ALIGNMENTS = ['left', 'center', 'right', 'justify'];

    /**
     * The typefaces that may be asked for, and why it is a list at all.
     *
     * A font name is a *reference to software on the machine that opens the
     * document*, not a description of how the text looks: a name nothing on
     * that machine provides is substituted silently, so a document set in
     * something exotic is a document that looks different to everyone who
     * reads it. These are the families Word ships with on both Windows and
     * macOS, which is the set that means the same thing in the office as it
     * does here.
     *
     * It is also what keeps the control honest. A free-text box would accept
     * a typo, a CSS keyword and a font stack, and all three reach the `.docx`
     * as a face Word then cannot find — a grant that is not there, which is
     * the same reason `UploadPolicy` offers a catalogue rather than a text
     * box.
     *
     * Public, because the editor's own dropdown is built from it: two lists
     * of one fact is how a family is offered and then refused on save.
     */
    public const FONT_FAMILIES = [
        'Arial',
        'Calibri',
        'Cambria',
        'Courier New',
        'Garamond',
        'Georgia',
        'Helvetica',
        'Tahoma',
        'Times New Roman',
        'Trebuchet MS',
        'Verdana',
    ];

    /**
     * The sizes offered, in points — Word's own list.
     *
     * Offered, not enforced: `sizeOf()` accepts any whole point in the window
     * below, because a document arriving from Word may be set in 10.5pt and
     * rounding somebody's text to the nearest listed size on a save they made
     * for another reason is formatting lost to tidiness.
     */
    public const FONT_SIZES = [8, 9, 10, 11, 12, 14, 16, 18, 20, 24, 28, 32, 36, 48, 72];

    private const FONT_MIN_PT = 6;

    private const FONT_MAX_PT = 144;

    /**
     * The one shape of `src` an image may carry: a picture this application
     * stored, named by its `public_id`.
     *
     * **This is where the old refusal to hold images turned into a rule about
     * where they live.** Dropping them outright was reasoned from a real cost
     * — a `data:` URI puts arbitrarily many megabytes of base64 into a column
     * written every two seconds, with no upload policy anywhere in the path —
     * and the conclusion drawn from it was too wide: a Word document with no
     * pictures in it is not an office document. What the cost actually argues
     * for is that the *column holds a link and never a payload*, which is this
     * pattern.
     *
     * Everything else is refused, and each kind for its own reason. A `data:`
     * URI is the payload this exists to keep out — `DocumentEditor` turns one
     * into a stored image before the markup ever reaches here, so one arriving
     * at this point is markup that came from somewhere else. An **external**
     * URL is worse than it looks: a document rendered with it reports every
     * reader of a confidential file to whoever owns that host, and it breaks
     * the day they take the picture down. And a `javascript:` or `file:` src
     * is the ordinary reason a sanitiser exists.
     */
    private const IMAGE_SRC = '#^/files/editor/image/[A-Za-z0-9]{26}$#';

    /**
     * How the text behaves around a picture.
     *
     * The same four `WordDocumentConverter` writes and reads back, named here
     * because this is where markup is decided and there is must be one list:
     * a value admitted here and unknown there is a layout somebody chooses and
     * loses on the next save.
     */
    public const IMAGE_WRAPS = ['inline', 'square', 'behind', 'front'];

    /** The size window a picture may be given, in pixels. */
    private const IMAGE_MIN_PX = 16;

    private const IMAGE_MAX_PX = 4000;

    /**
     * Rebuild this markup out of what is allowed.
     *
     * Returns a body fragment — no `<html>`, no `<body>`, no doctype — because
     * that is what the editor holds and what the converter is handed.
     */
    public static function sanitize(string $html): string
    {
        $html = trim($html);

        if ($html === '') {
            return '';
        }

        $source = new DOMDocument;

        /*
         * Parsed as a fragment inside a wrapper of our own, with
         * `libxml_use_internal_errors` swallowing the complaints: this is
         * somebody's half-finished paragraph arriving on a two-second
         * autosave, so malformed markup is the normal case and must clean to
         * something rather than refuse. The meta names the encoding because
         * without it libxml reads the bytes as ISO-8859-1 and a smart quote
         * becomes mojibake in the saved document.
         */
        libxml_use_internal_errors(true);
        $source->loadHTML(
            '<?xml encoding="UTF-8"><!DOCTYPE html><html><body><div id="editor-root">'.$html.'</div></body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );
        libxml_clear_errors();

        $root = $source->getElementById('editor-root');

        if ($root === null) {
            return '';
        }

        $target = new DOMDocument;
        $out = $target->createElement('div');
        $target->appendChild($out);

        self::copyChildren($root, $out, $target);

        $result = '';

        foreach ($out->childNodes as $child) {
            $result .= $target->saveHTML($child);
        }

        return trim($result);
    }

    /**
     * Is there anything here but whitespace and empty paragraphs?
     *
     * The three exceptions are the content that carries no text: a table, a
     * line break, and a picture. A document that is one scan and nothing else
     * is an ordinary thing to file, and reading it as empty is how a commit
     * comes to refuse the document somebody actually has.
     */
    public static function isBlank(string $html): bool
    {
        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) === ''
            && ! str_contains($html, '<table')
            && ! str_contains($html, '<br')
            && ! str_contains($html, '<hr')
            && ! str_contains($html, '<img');
    }

    private static function copyChildren(DOMNode $from, DOMNode $into, DOMDocument $target): void
    {
        foreach (iterator_to_array($from->childNodes) as $child) {
            self::copy($child, $into, $target);
        }
    }

    private static function copy(DOMNode $node, DOMNode $into, DOMDocument $target): void
    {
        if ($node instanceof DOMText) {
            $into->appendChild($target->createTextNode($node->nodeValue ?? ''));

            return;
        }

        if (! $node instanceof DOMElement) {
            // A comment, a processing instruction, a CDATA section: none of
            // them is content somebody typed, and all of them are places to
            // hide something.
            return;
        }

        $name = strtolower($node->nodeName);

        if (in_array($name, self::DISCARDED, true)) {
            return;
        }

        $name = self::RENAMED[$name] ?? $name;

        if (in_array($name, self::PARAGRAPH_WRAPPERS, true)) {
            $name = self::holdsBlocks($node) ? null : 'p';

            if ($name === null) {
                self::copyChildren($node, $into, $target);

                return;
            }
        }

        /*
         * A `<span>` is only ever its typography. Browsers emit them for
         * their own reasons — a caret position, an undo boundary, a copied
         * selection — so one with nothing this allowlist recognises is a
         * wrapper around text somebody typed, and keeping it would let every
         * autosave nest one more.
         */
        if ($name === 'span' && self::typographyOf($node) === null) {
            self::copyChildren($node, $into, $target);

            return;
        }

        /*
         * A page break exists *between* blocks and nowhere else.
         *
         * Half a page break inside a table cell is not something Word can
         * express, and it is not something the writer could cut the fragment
         * at without shredding the table around it. The rule is here rather
         * than in the converter because this is the gate: a control a page
         * merely declines to offer is a rule only the page keeps.
         */
        if ($name === 'hr' && ! $into->parentNode instanceof DOMDocument) {
            return;
        }

        if (! array_key_exists($name, self::ALLOWED)) {
            // Unwrapped, not dropped: the element is somebody else's wrapper
            // and the text inside it is the document.
            self::copyChildren($node, $into, $target);

            return;
        }

        $element = $target->createElement($name);

        foreach (self::ALLOWED[$name] as $attribute) {
            $value = self::attributeFor($node, $name, $attribute);

            if ($value !== null) {
                $element->setAttribute($attribute, $value);
            }
        }

        self::copyChildren($node, $element, $target);

        /*
         * An `<img>` whose `src` was refused is dropped rather than kept.
         *
         * Every other attribute here degrades gracefully — an `<a>` with no
         * `href` is still the words somebody wrote, a `<p>` with no alignment
         * is still the paragraph. An image is *only* its source: kept bare it
         * is a broken-image icon sitting in somebody's document, and written
         * into a `.docx` it is a picture Word cannot load.
         */
        if ($name === 'img' && ! $element->hasAttribute('src')) {
            return;
        }

        if (! $element->hasChildNodes() && ! in_array($name, self::VOID_OR_EMPTY_OK, true)) {
            return;
        }

        $into->appendChild($element);
    }

    /** @return string|null the cleaned value, or null to leave the attribute off */
    private static function attributeFor(DOMElement $node, string $tag, string $attribute): ?string
    {
        return match ($attribute) {
            'align' => self::alignmentOf($node),
            'href' => self::linkOf($node),
            'src' => self::imageOf($node),
            'width' => self::pixelsOf($node, 'width'),
            'height' => self::pixelsOf($node, 'height'),
            'data-wrap' => self::wrapOf($node),
            'colspan' => self::spanOf($node, 'colspan'),
            'border' => self::tableBorderOf($node),
            'style' => self::typographyOf($node),
            default => null,
        };
    }

    /**
     * A paragraph's alignment, read from either of the two places it arrives.
     *
     * `execCommand('justifyCenter')` writes `style="text-align: center"` in
     * one browser and `align="center"` in another, and the saved value is one
     * of four words either way — so it is parsed to a value here rather than
     * carried as the only surviving fragment of a `style` attribute.
     */
    private static function alignmentOf(DOMElement $node): ?string
    {
        $candidates = [strtolower(trim($node->getAttribute('align')))];

        if (preg_match('/text-align\s*:\s*([a-z]+)/i', $node->getAttribute('style'), $matches) === 1) {
            $candidates[] = strtolower($matches[1]);
        }

        foreach ($candidates as $candidate) {
            if (in_array($candidate, self::ALIGNMENTS, true)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The typography of a span, rebuilt from the properties that survive a
     * `.docx` in **both** directions.
     *
     * Four, and each earned its place by being readable back out of a written
     * document: the typeface (`w:rFonts`), the size (`w:sz`), the colour
     * (`w:color`) and small capitals (`w:smallCaps`). Highlighting, letter
     * spacing and line height are each written by PHPWord and **lost by its
     * reader**, so offering any of them would be formatting somebody applies,
     * autosaves and finds gone — which is the one failure this class exists
     * to prevent. Indentation is not even written.
     *
     * Returns a canonical declaration or null; null drops the attribute, and
     * on a `<span>` it unwraps the element.
     */
    private static function typographyOf(DOMElement $node): ?string
    {
        $style = $node->getAttribute('style');
        $declarations = [];

        $family = self::familyOf($node, $style);

        if ($family !== null) {
            $declarations[] = 'font-family: '.$family;
        }

        $size = self::sizeOf($style);

        if ($size !== null) {
            $declarations[] = 'font-size: '.$size.'pt';
        }

        $colour = self::colourOf($node, $style);

        if ($colour !== null) {
            $declarations[] = 'color: '.$colour;
        }

        /*
         * Read and kept, and deliberately not offered by the toolbar.
         *
         * A document arriving from Word may well be set in small capitals, and
         * dropping it because this editor has no button for it would be losing
         * somebody's formatting to our own incompleteness. The reverse — a
         * button for something the round trip cannot keep — is the thing that
         * is refused; this is its opposite and is simply conservation.
         */
        if (preg_match('/font-variant(?:-caps)?\s*:\s*small-caps/i', $style) === 1) {
            $declarations[] = 'font-variant: small-caps';
        }

        return $declarations === [] ? null : implode('; ', $declarations);
    }

    /**
     * The typeface asked for, from either spelling, matched case-insensitively
     * against the list and returned in the list's own capitalisation.
     *
     * Only the first family of a stack is considered: a stack is a *fallback
     * chain for a browser*, and a `.docx` carries one face. Taking the first
     * is what a browser would have rendered.
     */
    private static function familyOf(DOMElement $node, string $style): ?string
    {
        $candidates = [];

        if (preg_match('/font-family\s*:\s*([^;]+)/i', $style, $matches) === 1) {
            $candidates[] = explode(',', $matches[1])[0];
        }

        $candidates[] = $node->getAttribute('face');

        foreach ($candidates as $candidate) {
            $wanted = strtolower(trim($candidate, " \t\n\r\0\x0B\"'"));

            foreach (self::FONT_FAMILIES as $family) {
                if (strtolower($family) === $wanted) {
                    return $family;
                }
            }
        }

        return null;
    }

    /**
     * The size in whole points.
     *
     * Pixels are accepted and converted, because a browser writes `font-size`
     * in `px` whenever it is the one that chose the value, and refusing that
     * spelling would silently drop the size on exactly the browsers that set
     * it. 0.75pt to the pixel is the CSS definition, not an approximation.
     *
     * `<font size="1-7">` is deliberately **not** read. It is a seven-step
     * scale with no points in it, and the editor never produces one — it
     * rewrites the sentinel the browser gives it into a real size, which is
     * the only way `execCommand` can be made to speak points at all.
     */
    private static function sizeOf(string $style): ?int
    {
        if (preg_match('/font-size\s*:\s*([0-9]+(?:\.[0-9]+)?)\s*(pt|px)/i', $style, $matches) !== 1) {
            return null;
        }

        $value = (float) $matches[1];
        $points = (int) round(strtolower($matches[2]) === 'px' ? $value * 0.75 : $value);

        return $points >= self::FONT_MIN_PT && $points <= self::FONT_MAX_PT ? $points : null;
    }

    /**
     * The colour, as `#rrggbb` and nothing else.
     *
     * OOXML stores six hex digits, so that is the only form worth keeping; a
     * named colour and an `rgb()` triple are both converted rather than
     * refused, because a browser writes whichever it feels like and the person
     * only ever chose a swatch. A gradient, a `var()` or a colour function
     * nobody can resolve to six digits is dropped — the text keeps the
     * document's own colour, which is the right default and is readable.
     */
    private static function colourOf(DOMElement $node, string $style): ?string
    {
        $raw = null;

        if (preg_match('/(?<![-a-z])color\s*:\s*([^;]+)/i', $style, $matches) === 1) {
            $raw = trim($matches[1]);
        }

        $raw ??= trim($node->getAttribute('color'));

        if ($raw === '' || $raw === null) {
            return null;
        }

        if (preg_match('/^#?([0-9a-f]{6})$/i', $raw, $matches) === 1) {
            return '#'.strtolower($matches[1]);
        }

        if (preg_match('/^#?([0-9a-f]{3})$/i', $raw, $matches) === 1) {
            $short = strtolower($matches[1]);

            return '#'.$short[0].$short[0].$short[1].$short[1].$short[2].$short[2];
        }

        if (preg_match('/^rgba?\(\s*([0-9]{1,3})\s*,\s*([0-9]{1,3})\s*,\s*([0-9]{1,3})/i', $raw, $matches) === 1) {
            return '#'.implode('', array_map(
                static fn (string $part): string => str_pad(dechex(min(255, (int) $part)), 2, '0', STR_PAD_LEFT),
                [$matches[1], $matches[2], $matches[3]],
            ));
        }

        return null;
    }

    /**
     * An image's source, or nothing — which drops the `<img>` entirely,
     * because an image with no source is a broken-image icon in somebody's
     * document.
     *
     * Matched against one shape rather than parsed: this is not "is this URL
     * safe", a question with a long tail of answers, but "is this one of the
     * pictures we stored for this editor", which has exactly one.
     */
    private static function imageOf(DOMElement $node): ?string
    {
        $src = trim($node->getAttribute('src'));

        return preg_match(self::IMAGE_SRC, $src) === 1 ? $src : null;
    }

    /**
     * A picture's size in whole pixels, or nothing — which leaves it at the
     * size the bytes are.
     *
     * Bounded at both ends rather than merely parsed. Zero and a negative are
     * a picture nobody can see or click, which in an editor is a picture
     * somebody cannot get back; and a number in the tens of thousands is a
     * drawing PHPWord computes an extent for that Word then refuses, so the
     * document would save and not open. The ceiling is generous enough that
     * no real page reaches it.
     */
    private static function pixelsOf(DOMElement $node, string $attribute): ?string
    {
        $value = (int) trim($node->getAttribute($attribute));

        return $value >= self::IMAGE_MIN_PX && $value <= self::IMAGE_MAX_PX ? (string) $value : null;
    }

    /**
     * How the text behaves around a picture: the four Word calls "layout
     * options", and no more.
     *
     * `inline` is the default and is written as nothing, because an absent
     * attribute and `data-wrap="inline"` must not be two spellings of one
     * state — the second would then have to be kept in step everywhere the
     * first is assumed.
     */
    private static function wrapOf(DOMElement $node): ?string
    {
        $value = strtolower(trim($node->getAttribute('data-wrap')));

        return in_array($value, self::IMAGE_WRAPS, true) && $value !== 'inline' ? $value : null;
    }

    /**
     * A link's target, or nothing.
     *
     * Three schemes and a relative path, because everything else — `javascript:`
     * first among them — is a way to run code from a document somebody else
     * edited. A refused scheme leaves the `<a>` in place without an `href`,
     * so the words stay and only the jump is gone.
     */
    private static function linkOf(DOMElement $node): ?string
    {
        $href = trim($node->getAttribute('href'));

        if ($href === '' || str_starts_with($href, '/') || str_starts_with($href, '#')) {
            return $href === '' ? null : $href;
        }

        $scheme = strtolower((string) parse_url($href, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https', 'mailto'], true) ? $href : null;
    }

    /** Does this element hold anything that cannot sit inside a paragraph? */
    private static function holdsBlocks(DOMElement $node): bool
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement
                && in_array(strtolower(self::RENAMED[strtolower($child->nodeName)] ?? $child->nodeName), self::BLOCKS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a table is ruled, as the one value that survives the trip.
     *
     * **A boolean and not a width, a colour or a style**, because this has to
     * be the same subset in both directions and `border="1"` is the whole of
     * what PHPWord's HTML parser turns into `w:tblBorders` — a CSS `border`
     * on the element produces nothing at all, which is how a bordered table
     * came to be saved without its rules. Its reader hands back a
     * `Style\Table` carrying a border size, so the attribute is written out
     * again on the way in; anything finer would be a line somebody could see
     * on the surface and not in the document.
     *
     * Present at any value means ruled, which is the HTML reading of it, and
     * the value is normalised to `1` so a document cannot carry two spellings
     * of one fact.
     */
    private static function tableBorderOf(DOMElement $node): ?string
    {
        if (! $node->hasAttribute('border')) {
            return null;
        }

        return trim($node->getAttribute('border')) === '0' ? null : '1';
    }

    private static function spanOf(DOMElement $node, string $attribute): ?string
    {
        $value = (int) $node->getAttribute($attribute);

        // Bounded, because a `colspan` of two billion is a renderer crash
        // rather than a table.
        return $value > 1 && $value <= 64 ? (string) $value : null;
    }
}
