<?php

namespace App\Services\Documents;

use App\Support\EditorGrid;
use PhpOffice\PhpSpreadsheet\Calculation\Calculation;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Font;
use PhpOffice\PhpSpreadsheet\Style\Style;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use RuntimeException;
use Throwable;

/**
 * A `.xlsx` read as a grid, and written back from one.
 *
 * ## There is no lossless round trip here either, and for the same reason
 *
 * `WordDocumentConverter` says this at length and every word of it applies: a
 * workbook is read into the subset below and a **fresh** workbook is written
 * from that subset. It is not a patch. Charts, pivot tables, conditional
 * formatting, data validation, defined names, comments, images, print setup,
 * autofilters and sheet protection have no representation here and do not
 * survive being left out of one — so the editor says so before the first
 * keystroke, and every earlier version keeps everything, which is the real
 * mitigation.
 *
 * `.xlsm` is deliberately not in `EXTENSIONS`. A macro workbook re-written
 * without its macros is a working file turned into a broken one, and the loss
 * is invisible until somebody presses the button that no longer exists.
 *
 * ## One subset, stated once, in both directions
 *
 * `App\Support\EditorGrid` is the statement of it, and the admission test for
 * every property in it was the same one the Word toolbar had to pass: this
 * class must be able to write it **and** read it back out of the workbook it
 * just wrote. That is why there is a single hairline box and not a border
 * palette, why there is no indentation and no rotation, and why the number
 * formats are nine names rather than a code box — a format code is a small
 * language, and one this application cannot name is one it cannot promise to
 * hand back.
 *
 * ## Values, formulas and dates
 *
 * A cell carries `v` (what it holds) or `f` (a formula) or both — `f` with the
 * last computed `v` beside it, which is what the grid shows until the next
 * calculation. The browser never evaluates anything: `calculate()` is the one
 * evaluator, it runs on the server, and a grid with two evaluators in it is a
 * grid where the screen and the file disagree.
 *
 * A **date is carried as text**, in ISO order, rather than as the serial
 * number a workbook stores. The serial is the honest representation of the
 * file and a hopeless one to type: editing a date would mean typing 46,000.
 * So a cell whose number format is one of the three date formats is read out
 * as `yyyy-mm-dd` and written back as a serial, and the format code in the
 * file is what makes it a date in both directions.
 */
class SpreadsheetConverter
{
    /** The extensions this class claims. `.xlsm` is not one; see above. */
    public const EXTENSIONS = ['xlsx'];

    /**
     * Read a stored workbook as a grid.
     *
     * `$withoutSheet` is this application's own cover sheet, which the editor
     * lifts out before showing the workbook and the registrar draws back in
     * after the save — exactly as `WordCoverPage` is lifted out of a Word
     * document. It is named by the caller rather than recognised here,
     * because what the mark looks like is the business of the class that
     * writes it.
     *
     * @return array{sheets: list<array<string, mixed>>, active: int}
     *
     * @throws RuntimeException when the bytes are not a readable workbook, or
     *                          hold more than the editor can carry
     */
    public function toGrid(string $absolutePath, ?string $withoutSheet = null): array
    {
        try {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setIncludeCharts(false);
            $book = $reader->load($absolutePath);
        } catch (Throwable $e) {
            throw new RuntimeException('That workbook could not be read.', 0, $e);
        }

        $sheets = [];

        foreach ($book->getAllSheets() as $sheet) {
            if ($withoutSheet !== null && $sheet->getTitle() === $withoutSheet) {
                continue;
            }

            $sheets[] = $this->readSheet($sheet);
        }

        $book->disconnectWorksheets();

        if ($sheets === []) {
            $sheets[] = ['name' => 'Sheet1', 'rows' => 40, 'columns' => 12, 'cells' => []];
        }

        return EditorGrid::sanitize(['sheets' => $sheets, 'active' => 0]);
    }

    /**
     * Write a grid as a workbook at `$destination`.
     *
     * @param  array<array-key, mixed>|string  $grid
     *
     * @throws RuntimeException when the workbook cannot be built or written
     */
    public function toXlsx(array|string $grid, string $destination): void
    {
        $grid = EditorGrid::sanitize($grid);

        $book = new Spreadsheet;
        $book->removeSheetByIndex(0);

        try {
            foreach ($grid['sheets'] as $index => $sheet) {
                $this->writeSheet($book->createSheet($index), $sheet);
            }

            $book->setActiveSheetIndex($grid['active']);

            (new XlsxWriter($book))->save($destination);
        } catch (Throwable $e) {
            throw new RuntimeException('These edits could not be written as a workbook.', 0, $e);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    /**
     * Every formula in this grid, evaluated, with its answer beside it.
     *
     * **The one evaluator, and it is on the server.** A spreadsheet is only
     * useful if a formula answers, and the obvious way to make one answer
     * quickly is to evaluate it in the browser — which is a second
     * implementation of Excel's function library, disagreeing with the first
     * the moment either is extended, and disagreeing silently because a
     * number is a number. So the grid is evaluated where it is going to be
     * written, by the library that will write it, and the page asks: an
     * autosave carries the answers back.
     *
     * A formula that cannot be evaluated answers with its error text, as
     * Excel's own `#VALUE!` does, rather than failing the request — one bad
     * formula must not stop the other forty from answering.
     *
     * @param  array<array-key, mixed>|string  $grid
     * @return array<string, array<string, scalar|null>> sheet name → address → value
     */
    public function calculate(array|string $grid): array
    {
        $grid = EditorGrid::sanitize($grid);
        $book = new Spreadsheet;
        $book->removeSheetByIndex(0);

        $answers = [];

        try {
            foreach ($grid['sheets'] as $index => $sheet) {
                $this->writeSheet($book->createSheet($index), $sheet, styles: false);
            }

            Calculation::getInstance($book)->clearCalculationCache();

            foreach ($grid['sheets'] as $index => $sheet) {
                $worksheet = $book->getSheet($index);
                $values = [];

                foreach ($sheet['cells'] as $address => $cell) {
                    if (! isset($cell['f'])) {
                        continue;
                    }

                    try {
                        $value = $worksheet->getCell($address)->getCalculatedValue();
                    } catch (Throwable $e) {
                        $value = '#ERROR!';
                    }

                    $values[$address] = $this->scalar($value);
                }

                if ($values !== []) {
                    $answers[$sheet['name']] = $values;
                }
            }
        } catch (Throwable $e) {
            return [];
        } finally {
            $book->disconnectWorksheets();
        }

        return $answers;
    }

    /**
     * One worksheet, read.
     *
     * Bounded by `EditorGrid`'s own limits rather than by the sheet's extent,
     * and the bound is a **refusal** rather than a truncation: the editor
     * holds the whole document and a commit writes the whole document back,
     * so a workbook it could only partly load would be cut down by its own
     * save. That is the same rule `DocumentEditor::MAX_BYTES` states, applied
     * to the one dimension a byte count does not describe.
     *
     * @return array<string, mixed>
     */
    private function readSheet(Worksheet $sheet): array
    {
        $rows = max(1, $sheet->getHighestDataRow());
        $columns = max(1, EditorGrid::columnIndex($sheet->getHighestDataColumn()) + 1);

        if ($rows > EditorGrid::MAX_ROWS || $columns > EditorGrid::MAX_COLUMNS) {
            throw new RuntimeException(sprintf(
                'The sheet "%s" is %d by %d, which is larger than this editor can hold whole (%d by %d). '
                    .'Editing it here would save back less than it holds.',
                $sheet->getTitle(),
                $rows,
                $columns,
                EditorGrid::MAX_ROWS,
                EditorGrid::MAX_COLUMNS,
            ));
        }

        $cells = [];

        $default = $sheet->getParentOrThrow()->getDefaultStyle()->getFont();

        foreach ($sheet->getRowIterator(1, $rows) as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $read = $this->readCell($sheet, $cell, $default);

                if ($read !== null) {
                    $cells[$cell->getCoordinate()] = $read;
                }
            }
        }

        $widths = [];

        foreach ($sheet->getColumnDimensions() as $dimension) {
            $index = EditorGrid::columnIndex($dimension->getColumnIndex());

            if ($dimension->getWidth() > 0 && $index < $columns) {
                // Excel's width is in characters of the default font; the
                // grid draws pixels. The constant is the one Excel itself
                // documents for an 11pt Calibri column.
                $widths[$index] = (int) round($dimension->getWidth() * 7 + 5);
            }
        }

        $heights = [];

        foreach ($sheet->getRowDimensions() as $dimension) {
            if ($dimension->getRowHeight() > 0 && $dimension->getRowIndex() <= $rows) {
                // Points to pixels at 96dpi.
                $heights[$dimension->getRowIndex() - 1] = (int) round($dimension->getRowHeight() / 0.75);
            }
        }

        return [
            'name' => $sheet->getTitle(),
            // A little room to type in, so a workbook does not open with its
            // last row flush against the bottom of the grid.
            'rows' => min(EditorGrid::MAX_ROWS, max($rows + 10, 40)),
            'columns' => min(EditorGrid::MAX_COLUMNS, max($columns + 2, 12)),
            'cells' => $cells,
            'widths' => $widths,
            'heights' => $heights,
            'merges' => array_values(array_map(strval(...), array_keys($sheet->getMergeCells()))),
            'frozen' => $sheet->getFreezePane() !== null,
        ];
    }

    /**
     * One cell, read: what it holds and how it is drawn.
     *
     * The **cached** answer of a formula is what comes back, not a fresh
     * evaluation — opening a workbook must not take as long as recalculating
     * it, and the number in the file is the number the person who saved it
     * was looking at. `calculate()` is where a fresh answer comes from, and
     * the page asks for one on the first autosave.
     *
     * @return array<string, mixed>|null
     */
    private function readCell(Worksheet $sheet, Cell $cell, Font $default): ?array
    {
        $style = $sheet->getStyle($cell->getCoordinate());
        $format = $this->formatName($style->getNumberFormat()->getFormatCode());
        $value = $cell->getValue();

        $out = [];

        /*
         * Asked of the **data type**, never of the leading character. A cell
         * holding the literal text `=rate` is a note somebody typed, and
         * reading it as a formula turns it into one — which then fails to
         * evaluate, so the note becomes `#NAME?` on the next calculation.
         * The file already distinguishes the two; this only has to not
         * discard that.
         */
        if ($cell->getDataType() === DataType::TYPE_FORMULA) {
            $out['f'] = (string) $value;
            $out['v'] = $this->scalar($cell->getOldCalculatedValue());
        } elseif ($value !== null && $value !== '') {
            $out['v'] = $this->readValue($value, $format);
        }

        $drawn = $this->readStyle($style, $format, $default);

        if ($drawn !== []) {
            $out['s'] = $drawn;
        }

        return $out === [] ? null : $out;
    }

    /** A stored value as the grid holds it; a date as text. */
    private function readValue(mixed $value, string $format): string|int|float|bool|null
    {
        if (in_array($format, ['date', 'datetime', 'time'], true) && is_numeric($value)) {
            $when = ExcelDate::excelToDateTimeObject((float) $value);

            return $when->format(match ($format) {
                'date' => 'Y-m-d',
                'time' => 'H:i',
                default => 'Y-m-d H:i',
            });
        }

        return $this->scalar($value);
    }

    /**
     * A cell's formatting, as the subset holds it.
     *
     * @return array<string, mixed>
     */
    private function readStyle(Style $style, string $format, Font $default): array
    {
        $out = [];
        $font = $style->getFont();

        if ($font->getBold()) {
            $out['b'] = true;
        }

        if ($font->getItalic()) {
            $out['i'] = true;
        }

        if ($font->getUnderline() !== null && $font->getUnderline() !== 'none') {
            $out['u'] = true;
        }

        if ($font->getStrikethrough()) {
            $out['st'] = true;
        }

        /*
         * **Only where it differs from the workbook's own default**, which is
         * the difference between a grid of a few hundred cells and one of a
         * hundred thousand. Every cell in a workbook carries a resolved font,
         * so reading the face and the size off each one recorded "Calibri 11"
         * against every empty cell in the sheet — a draft of megabytes,
         * written every two seconds, describing nothing anybody chose.
         */
        if ($font->getName() !== $default->getName() && in_array($font->getName(), EditorGrid::FONT_FAMILIES, true)) {
            $out['ff'] = $font->getName();
        }

        $size = (int) round((float) $font->getSize());

        if ($size !== (int) round((float) $default->getSize()) && in_array($size, EditorGrid::FONT_SIZES, true)) {
            $out['fs'] = $size;
        }

        $colour = EditorGrid::colour('#'.substr((string) $font->getColor()->getRGB(), -6));

        if ($colour !== null && $colour !== '#000000') {
            $out['c'] = $colour;
        }

        if ($style->getFill()->getFillType() === Fill::FILL_SOLID) {
            $fill = EditorGrid::colour('#'.substr((string) $style->getFill()->getStartColor()->getRGB(), -6));

            if ($fill !== null && $fill !== '#ffffff') {
                $out['bg'] = $fill;
            }
        }

        $align = match ($style->getAlignment()->getHorizontal()) {
            Alignment::HORIZONTAL_LEFT => 'left',
            Alignment::HORIZONTAL_CENTER => 'center',
            Alignment::HORIZONTAL_RIGHT => 'right',
            default => null,
        };

        if ($align !== null) {
            $out['a'] = $align;
        }

        $vertical = match ($style->getAlignment()->getVertical()) {
            Alignment::VERTICAL_TOP => 'top',
            Alignment::VERTICAL_CENTER => 'middle',
            default => null,
        };

        if ($vertical !== null) {
            $out['va'] = $vertical;
        }

        if ($style->getAlignment()->getWrapText()) {
            $out['wrap'] = true;
        }

        if ($format !== 'general') {
            $out['nf'] = $format;
        }

        if ($style->getBorders()->getBottom()->getBorderStyle() !== Border::BORDER_NONE) {
            $out['border'] = true;
        }

        return $out;
    }

    /**
     * One worksheet, written.
     *
     * `$styles: false` is the calculation path, which needs the values and the
     * formulas and nothing else — building a style record per cell to throw it
     * away again is the slow half of writing a workbook.
     *
     * @param  array<string, mixed>  $sheet
     */
    private function writeSheet(Worksheet $worksheet, array $sheet, bool $styles = true): void
    {
        $worksheet->setTitle($sheet['name']);

        foreach ($sheet['cells'] as $address => $cell) {
            $this->writeCell($worksheet, (string) $address, $cell, $styles);
        }

        if (! $styles) {
            return;
        }

        foreach ($sheet['widths'] as $index => $width) {
            $worksheet->getColumnDimension(EditorGrid::columnLetters((int) $index))
                ->setWidth(max(1, ($width - 5) / 7));
        }

        foreach ($sheet['heights'] as $index => $height) {
            $worksheet->getRowDimension((int) $index + 1)->setRowHeight($height * 0.75);
        }

        foreach ($sheet['merges'] as $range) {
            $worksheet->mergeCells($range);
        }

        if ($sheet['frozen']) {
            $worksheet->freezePane('A2');
        }
    }

    /**
     * One cell, written.
     *
     * **A value is written explicitly where it could be read as something
     * else**, and that is not a nicety: a cell holding the literal text
     * `=rate` or `-12` or `0917...` is content somebody typed, and letting
     * the writer infer a type from it turns a phone number into a number
     * missing its leading zero and a note into a broken formula. The grid
     * already distinguishes the two — `f` is a formula and `v` is a value —
     * so the writer is told rather than asked.
     *
     * @param  array<string, mixed>  $cell
     */
    private function writeCell(Worksheet $worksheet, string $address, array $cell, bool $styles): void
    {
        $style = $cell['s'] ?? [];
        $format = $styles ? ($style['nf'] ?? 'general') : 'general';

        if (isset($cell['f'])) {
            $worksheet->getCell($address)->setValueExplicit($cell['f'], DataType::TYPE_FORMULA);
        } elseif (array_key_exists('v', $cell)) {
            $this->writeValue($worksheet->getCell($address), $cell['v'], (string) ($style['nf'] ?? 'general'));
        }

        if (! $styles || $style === []) {
            return;
        }

        $this->writeStyle($worksheet->getStyle($address), $style);
    }

    /** A grid value as the workbook stores it; text back into a date serial. */
    private function writeValue(Cell $cell, mixed $value, string $format): void
    {
        if (is_bool($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_BOOL);

            return;
        }

        if (in_array($format, ['date', 'datetime', 'time'], true) && is_string($value)) {
            $time = strtotime($format === 'time' ? '1970-01-01 '.$value : $value);

            if ($time !== false) {
                $cell->setValueExplicit(ExcelDate::timestampToExcel($time), DataType::TYPE_NUMERIC);

                return;
            }
        }

        if (is_int($value) || is_float($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_NUMERIC);

            return;
        }

        $text = (string) $value;

        // Still numeric as text — `12.5` typed into a plain cell is a number,
        // and storing it as text is what produces a column that will not sum.
        if ($format !== 'text' && is_numeric($text)) {
            $cell->setValueExplicit($text + 0, DataType::TYPE_NUMERIC);

            return;
        }

        $cell->setValueExplicit($text, DataType::TYPE_STRING);
    }

    /** @param array<string, mixed> $style */
    private function writeStyle(Style $target, array $style): void
    {
        $font = $target->getFont();

        $font->setBold(! empty($style['b']));
        $font->setItalic(! empty($style['i']));
        $font->setUnderline(empty($style['u']) ? 'none' : 'single');
        $font->setStrikethrough(! empty($style['st']));

        if (isset($style['ff'])) {
            $font->setName($style['ff']);
        }

        if (isset($style['fs'])) {
            $font->setSize($style['fs']);
        }

        if (isset($style['c'])) {
            $font->getColor()->setRGB(substr($style['c'], 1));
        }

        if (isset($style['bg'])) {
            $target->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(substr($style['bg'], 1));
        }

        if (isset($style['a'])) {
            $target->getAlignment()->setHorizontal(match ($style['a']) {
                'left' => Alignment::HORIZONTAL_LEFT,
                'center' => Alignment::HORIZONTAL_CENTER,
                default => Alignment::HORIZONTAL_RIGHT,
            });
        }

        if (isset($style['va'])) {
            $target->getAlignment()->setVertical(
                $style['va'] === 'top' ? Alignment::VERTICAL_TOP : Alignment::VERTICAL_CENTER
            );
        }

        if (! empty($style['wrap'])) {
            $target->getAlignment()->setWrapText(true);
        }

        if (isset($style['nf']) && EditorGrid::NUMBER_FORMATS[$style['nf']] !== null) {
            $target->getNumberFormat()->setFormatCode(EditorGrid::NUMBER_FORMATS[$style['nf']]);
        }

        if (! empty($style['border'])) {
            $target->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        }
    }

    /** Which of the named formats this code is, or `general`. */
    private function formatName(?string $code): string
    {
        if ($code === null || $code === '' || $code === 'General') {
            return 'general';
        }

        $name = array_search($code, EditorGrid::NUMBER_FORMATS, true);

        if (is_string($name)) {
            return $name;
        }

        /*
         * A code this application cannot name is still *recognisably* a date
         * or a time, and reading one as a bare serial number would put 46,000
         * on screen where somebody wrote a date. So the shape is read even
         * where the exact code is not kept — which is a loss the editor
         * states rather than one it hides.
         */
        return match (true) {
            preg_match('#[dmy]#i', $code) === 1 && preg_match('#[hs]#i', $code) === 1 => 'datetime',
            preg_match('#[dy]#i', $code) === 1 => 'date',
            preg_match('#h#i', $code) === 1 => 'time',
            str_contains($code, '%') => 'percent',
            $code === '@' => 'text',
            default => 'general',
        };
    }

    /** Anything PhpSpreadsheet hands back, as something JSON can carry. */
    private function scalar(mixed $value): string|int|float|bool|null
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        return is_object($value) && method_exists($value, '__toString') ? (string) $value : null;
    }
}
