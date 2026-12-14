<?php

namespace App\Support;

/**
 * What a workbook is, while somebody is editing it.
 *
 * This is `EditorHtml`'s opposite number, and it exists for exactly the same
 * reason: a draft arrives from a browser every two seconds, and whatever is
 * written into `file_edit_drafts.body` must already be safe and already be
 * inside the subset `SpreadsheetConverter` can write back. A reader that has
 * to remember to be careful is the arrangement that fails the first time
 * somebody adds a second reader.
 *
 * ## One subset, stated once, in both directions
 *
 * Every property named here is one `SpreadsheetConverter` **writes into a
 * workbook and reads back out of the workbook it just wrote**. That is the
 * whole admission test, and it is why there is no border style beyond a
 * single hairline box, no conditional formatting, no chart and no data
 * validation: each is something PhpSpreadsheet can write and will not hand
 * back in the same shape, which makes it formatting somebody applies,
 * autosaves, and silently loses — worse than a button that was never there.
 *
 * ## Why this is a shape and not markup
 *
 * The Word editor's defence is an allowlist over `DOMDocument`, because bold
 * and a table *are* markup there and there is no inert representation of
 * them. A grid has one: a cell is a string and a style is a handful of named
 * values, neither of which is ever interpolated into a page. So the gate here
 * is a **shape** check — unknown keys dropped, every value bounded, every
 * enumeration closed — and the grid the page draws is built from data by Vue,
 * never from markup. A cell holding `<script>` is a cell holding eight
 * characters.
 *
 * ## Nothing here is an authorization subject
 *
 * A sheet, a cell and a merge grant nothing and reach nothing. The file is
 * the only subject, resolved exactly as it is for every other read of its
 * bytes — which is the same promise `StoredBytes` makes for a version.
 */
class EditorGrid
{
    /** Sheets in one workbook. Excel's own limit is memory; this is a screen. */
    public const MAX_SHEETS = 12;

    /** Rows and columns a sheet may carry. */
    public const MAX_ROWS = 2000;

    public const MAX_COLUMNS = 64;

    /** Characters in one cell. Excel's limit is 32,767; this is a document. */
    public const MAX_CELL = 4000;

    /** Merged ranges in one sheet. */
    public const MAX_MERGES = 200;

    /**
     * The number formats offered, by name, with the Excel code each means.
     *
     * Named rather than free text, for the reason the typeface list is a list
     * and not a box: a format code is a small language, an invalid one is
     * silently ignored by Excel, and a code this application cannot name is a
     * code it cannot promise to read back. `general` is the absence of a
     * format and is stored as null.
     *
     * The peso is spelled with its own symbol rather than borrowed from the
     * locale, because a workbook opens on somebody else's machine.
     */
    public const NUMBER_FORMATS = [
        'general' => null,
        'number' => '#,##0.00',
        'integer' => '#,##0',
        'peso' => '"₱"#,##0.00',
        'percent' => '0.00%',
        'date' => 'yyyy-mm-dd',
        'datetime' => 'yyyy-mm-dd hh:mm',
        'time' => 'hh:mm',
        'text' => '@',
    ];

    /** The typefaces, which are `EditorHtml`'s — one list for one editor. */
    public const FONT_FAMILIES = EditorHtml::FONT_FAMILIES;

    /** The sizes, in points. */
    public const FONT_SIZES = [8, 9, 10, 11, 12, 14, 16, 18, 20, 24, 28, 32, 36, 48];

    /** Horizontal alignments a cell may carry. `auto` is the absence of one. */
    public const ALIGNMENTS = ['auto', 'left', 'center', 'right'];

    /** Vertical alignments. */
    public const VERTICAL_ALIGNMENTS = ['bottom', 'middle', 'top'];

    /** Column width and row height, in pixels, as the grid draws them. */
    public const MIN_WIDTH = 24;

    public const MAX_WIDTH = 600;

    public const MIN_HEIGHT = 18;

    public const MAX_HEIGHT = 300;

    public const DEFAULT_WIDTH = 104;

    public const DEFAULT_HEIGHT = 26;

    /**
     * A workbook from whatever the browser sent, bounded and closed.
     *
     * Never throws: a draft arriving malformed is answered with the nearest
     * workbook this can make of it, because the alternative is an autosave
     * that refuses and a person who finds out at the commit. The commit is
     * where a refusal belongs, and it is the converter that makes it.
     *
     * @param  array<array-key, mixed>|string  $input
     * @return array{sheets: list<array<string, mixed>>, active: int}
     */
    public static function sanitize(array|string $input): array
    {
        $raw = is_string($input) ? json_decode($input, true) : $input;

        if (! is_array($raw)) {
            $raw = [];
        }

        $sheets = [];

        foreach (array_slice(self::listOf($raw['sheets'] ?? []), 0, self::MAX_SHEETS) as $index => $sheet) {
            if (is_array($sheet)) {
                $sheets[] = self::sheet($sheet, $index, $sheets);
            }
        }

        if ($sheets === []) {
            $sheets[] = self::sheet([], 0, []);
        }

        $active = (int) ($raw['active'] ?? 0);

        return [
            'sheets' => $sheets,
            'active' => max(0, min($active, count($sheets) - 1)),
        ];
    }

    /** The same, as the string the draft column holds. */
    public static function encode(array|string $input): string
    {
        return (string) json_encode(self::sanitize($input), JSON_UNESCAPED_UNICODE);
    }

    /**
     * One sheet, with a name no other sheet in this workbook already has.
     *
     * The uniqueness is enforced here rather than left to the writer, because
     * two sheets of one name is a workbook Excel refuses outright — so the
     * failure would arrive at the save, having been visible on screen for an
     * hour.
     *
     * @param  array<array-key, mixed>  $sheet
     * @param  list<array<string, mixed>>  $taken
     * @return array<string, mixed>
     */
    private static function sheet(array $sheet, int $index, array $taken): array
    {
        $name = self::sheetName($sheet['name'] ?? '', $index);
        $used = array_map(fn (array $other): string => strtolower((string) $other['name']), $taken);

        $candidate = $name;
        $suffix = 2;

        while (in_array(strtolower($candidate), $used, true)) {
            $candidate = self::sheetName($name.' ('.$suffix++.')', $index);
        }

        $rows = self::bounded($sheet['rows'] ?? 40, 1, self::MAX_ROWS, 40);
        $columns = self::bounded($sheet['columns'] ?? 12, 1, self::MAX_COLUMNS, 12);

        return [
            'name' => $candidate,
            'rows' => $rows,
            'columns' => $columns,
            'cells' => self::cells($sheet['cells'] ?? [], $rows, $columns),
            'widths' => self::sizes($sheet['widths'] ?? [], $columns, self::MIN_WIDTH, self::MAX_WIDTH),
            'heights' => self::sizes($sheet['heights'] ?? [], $rows, self::MIN_HEIGHT, self::MAX_HEIGHT),
            'merges' => self::merges($sheet['merges'] ?? []),
            'frozen' => (bool) ($sheet['frozen'] ?? false),
        ];
    }

    /**
     * A sheet's name, inside Excel's own rules.
     *
     * Thirty-one characters, and none of `[]:*?/\`. These are the workbook
     * format's limits rather than this application's taste, which is why they
     * are applied by trimming rather than by refusing: a name somebody typed
     * is not worth losing a save over.
     */
    private static function sheetName(mixed $name, int $index): string
    {
        $name = trim(preg_replace('#[\[\]:*?/\\\\]+#u', ' ', (string) $name) ?? '');
        $name = trim(preg_replace('#\s+#u', ' ', $name) ?? '');

        if ($name === '') {
            return 'Sheet'.($index + 1);
        }

        return mb_substr($name, 0, 31);
    }

    /**
     * The cells that hold something, keyed `A1`.
     *
     * Sparse on purpose: a 2,000 × 64 sheet is 128,000 cells and a document
     * holds a few hundred of them, so a dense array would put megabytes of
     * nulls through the column on every autosave. The key is the address, so
     * inserting a row is a rewrite of the keys — which is the browser's job
     * and is why it is the browser that holds the grid.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function cells(mixed $cells, int $rows, int $columns): array
    {
        if (! is_array($cells)) {
            return [];
        }

        $out = [];

        foreach ($cells as $address => $cell) {
            $address = strtoupper((string) $address);

            if (! is_array($cell) || preg_match('#^([A-Z]{1,3})([0-9]{1,5})$#', $address, $at) !== 1) {
                continue;
            }

            if (self::columnIndex($at[1]) >= $columns || (int) $at[2] > $rows || (int) $at[2] < 1) {
                continue;
            }

            $value = self::cell($cell);

            if ($value !== null) {
                $out[$address] = $value;
            }
        }

        ksort($out);

        return $out;
    }

    /**
     * One cell: what it holds, and how it is drawn.
     *
     * A cell with no content and no style is **dropped**, which is what keeps
     * a sheet somebody has typed in and cleared from growing a row of empty
     * objects per visit.
     *
     * @param  array<array-key, mixed>  $cell
     * @return array<string, mixed>|null
     */
    private static function cell(array $cell): ?array
    {
        $out = [];

        $formula = trim((string) ($cell['f'] ?? ''));

        if ($formula !== '' && str_starts_with($formula, '=')) {
            $out['f'] = mb_substr($formula, 0, self::MAX_CELL);
        }

        $value = $cell['v'] ?? null;

        if (is_bool($value)) {
            $out['v'] = $value;
        } elseif (is_int($value) || is_float($value)) {
            $out['v'] = $value;
        } elseif (is_string($value) && $value !== '') {
            $out['v'] = mb_substr($value, 0, self::MAX_CELL);
        }

        $style = self::style($cell['s'] ?? []);

        if ($style !== []) {
            $out['s'] = $style;
        }

        return $out === [] ? null : $out;
    }

    /**
     * A cell's formatting, every value closed.
     *
     * Absent means "as the sheet draws it", so an unset property is never
     * written into the workbook — which is what lets a cell somebody has
     * never formatted cost three bytes rather than a full style record.
     *
     * @return array<string, mixed>
     */
    private static function style(mixed $style): array
    {
        if (! is_array($style)) {
            return [];
        }

        $out = [];

        foreach (['b', 'i', 'u', 'st', 'wrap'] as $flag) {
            if (! empty($style[$flag])) {
                $out[$flag] = true;
            }
        }

        $family = self::oneOf($style['ff'] ?? null, self::FONT_FAMILIES);

        if ($family !== null) {
            $out['ff'] = $family;
        }

        $size = (int) ($style['fs'] ?? 0);

        if (in_array($size, self::FONT_SIZES, true)) {
            $out['fs'] = $size;
        }

        foreach (['c' => 'c', 'bg' => 'bg'] as $key => $as) {
            $colour = self::colour($style[$key] ?? null);

            if ($colour !== null) {
                $out[$as] = $colour;
            }
        }

        $align = self::oneOf($style['a'] ?? null, self::ALIGNMENTS);

        if ($align !== null && $align !== 'auto') {
            $out['a'] = $align;
        }

        $vertical = self::oneOf($style['va'] ?? null, self::VERTICAL_ALIGNMENTS);

        if ($vertical !== null && $vertical !== 'bottom') {
            $out['va'] = $vertical;
        }

        $format = (string) ($style['nf'] ?? 'general');

        if ($format !== 'general' && array_key_exists($format, self::NUMBER_FORMATS)) {
            $out['nf'] = $format;
        }

        if (! empty($style['border'])) {
            $out['border'] = true;
        }

        return $out;
    }

    /**
     * The merged ranges, each `A1:B2` and each inside the sheet.
     *
     * A merge is a property of the sheet rather than of a cell, because it is
     * about two addresses and a cell knows one. Overlaps are not resolved
     * here: Excel takes the first and the browser never offers a second over
     * the same cells, and inventing a resolution would be this class deciding
     * something about somebody's layout.
     *
     * @return list<string>
     */
    private static function merges(mixed $merges): array
    {
        $out = [];

        foreach (self::listOf($merges) as $range) {
            $range = strtoupper(trim((string) $range));

            if (preg_match('#^[A-Z]{1,3}[0-9]{1,5}:[A-Z]{1,3}[0-9]{1,5}$#', $range) === 1) {
                $out[] = $range;
            }

            if (count($out) >= self::MAX_MERGES) {
                break;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Column widths or row heights, keyed by index, in pixels.
     *
     * @return array<int, int>
     */
    private static function sizes(mixed $sizes, int $limit, int $min, int $max): array
    {
        if (! is_array($sizes)) {
            return [];
        }

        $out = [];

        foreach ($sizes as $index => $size) {
            $index = (int) $index;

            if ($index < 0 || $index >= $limit) {
                continue;
            }

            $value = (int) round((float) $size);

            if ($value >= $min && $value <= $max) {
                $out[$index] = $value;
            }
        }

        ksort($out);

        return $out;
    }

    /** `#rrggbb`, lower case, or null. The one colour spelling stored. */
    public static function colour(mixed $value): ?string
    {
        // `/` delimits rather than `#`, because `#` is the first character of
        // the thing being matched.
        if (! is_string($value) || preg_match('/^#?([0-9a-f]{6})$/i', trim($value), $match) !== 1) {
            return null;
        }

        return '#'.strtolower($match[1]);
    }

    /** A zero-based column index from `A`, `AB`, `ZZ`. */
    public static function columnIndex(string $letters): int
    {
        $index = 0;

        foreach (str_split(strtoupper($letters)) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return $index - 1;
    }

    /** `A`, `AB`, `ZZ` from a zero-based column index. */
    public static function columnLetters(int $index): string
    {
        $letters = '';

        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letters = chr(65 + (($n - 1) % 26)).$letters;
        }

        return $letters;
    }

    /** @param list<string> $allowed */
    private static function oneOf(mixed $value, array $allowed): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return in_array($value, $allowed, true) ? $value : null;
    }

    private static function bounded(mixed $value, int $min, int $max, int $fallback): int
    {
        $value = (int) $value;

        return $value < $min || $value > $max ? $fallback : $value;
    }

    /** @return list<mixed> */
    private static function listOf(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }
}
