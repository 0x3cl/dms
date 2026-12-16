<?php

namespace App\Services\Files;

use App\Support\FileTypes;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

/**
 * What a file says, as plain text.
 *
 * Five extractors, each named for the claim it makes about its own output,
 * because "the words in this document" and "what a program thought the words in
 * this picture probably were" are not the same statement and a search that
 * reported them identically would be overstating one of them.
 *
 * Three rules hold across all of them.
 *
 * **Every extractor is allowed to fail**, and a failure is an answer. There is
 * no toolchain this application may assume — `QrLabelService` is already on
 * record about Imagick, and `pdftotext` and `tesseract` are further out still —
 * so an absent program means "no text for this file" and never an error on a
 * screen somebody was uploading from. `setup:doctor` is where their absence is
 * reported, which is where a fact about the server belongs.
 *
 * **Nothing is read unbounded.** A text index is built from the beginning of a
 * file: `MAX_BYTES` is what will be read off the disk and `MAX_CHARACTERS` is
 * what will be kept. A log or an export is routinely enormous and routinely
 * only interesting at the top, which is the same reading `FilePreview`'s text
 * mode already takes — and an editor is the one thing that may *not* read to a
 * ceiling, because its save writes the whole file back. This writes nothing
 * back.
 *
 * **No byte of the file is ever interpreted.** The output is text, stored as
 * text, searched as text and rendered by nothing. There is no path here by
 * which a crafted document becomes markup on a page.
 */
class TextExtractor
{
    /** How much of a file is read off the disk. */
    public const MAX_BYTES = 8 * 1024 * 1024;

    /** How much of the extracted text is kept. */
    public const MAX_CHARACTERS = 200_000;

    /** Seconds any external program is given before it is abandoned. */
    private const TIMEOUT = 20;

    public const SOURCE_PLAIN = 'plain';

    public const SOURCE_WORD = 'word';

    public const SOURCE_SHEET = 'sheet';

    public const SOURCE_PDF = 'pdf';

    public const SOURCE_OCR = 'ocr';

    /**
     * Read a file on the local filesystem.
     *
     * Takes a path rather than a `File`, because an extractor that resolved
     * rows would be a second place access is decided — everything here is
     * called by the index, which has already established what it is looking at.
     *
     * @return array{body: string, source: string}|null
     */
    public function extract(string $path, string $extension): ?array
    {
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $extension = FileTypes::normalize($extension);

        try {
            $extracted = match (true) {
                FileTypes::isPlainText($extension) => $this->plain($path),
                in_array($extension, ['docx'], true) => $this->word($path),
                in_array($extension, ['xlsx', 'xlsm'], true) => $this->sheet($path),
                $extension === 'pdf' => $this->pdf($path),
                FileTypes::group($extension) === 'images' => $this->ocr($path),
                default => null,
            };
        } catch (Throwable $failure) {
            // A file this cannot read is a file with no text, not an error on
            // the screen somebody uploaded it from.
            Log::warning('Text extraction failed.', [
                'extension' => $extension,
                'reason' => $failure->getMessage(),
            ]);

            return null;
        }

        if ($extracted === null) {
            return null;
        }

        $body = $this->tidy($extracted['body']);

        return $body === '' ? null : ['body' => $body, 'source' => $extracted['source']];
    }

    /** Which extensions this will even attempt, for the backfill command's sake. */
    public function handles(string $extension): bool
    {
        $extension = FileTypes::normalize($extension);

        return FileTypes::isPlainText($extension)
            || in_array($extension, ['docx', 'xlsx', 'xlsm', 'pdf'], true)
            || FileTypes::group($extension) === 'images';
    }

    /** @return array{body: string, source: string} */
    private function plain(string $path): array
    {
        return [
            'body' => (string) file_get_contents($path, false, null, 0, self::MAX_BYTES),
            'source' => self::SOURCE_PLAIN,
        ];
    }

    /**
     * A `.docx` is a zip; the words are the text nodes of its main part.
     *
     * Read straight out of `word/document.xml` rather than through PHPWord,
     * because this needs the words and not the document: the converter builds a
     * whole object graph of styles and tables to produce markup nothing here
     * will render, and it throws on documents this would rather index poorly
     * than not at all. Paragraph and break elements become newlines first, or
     * every paragraph in the file would run into the next word.
     *
     * @return array{body: string, source: string}|null
     */
    private function word(string $path): ?array
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            return null;
        }

        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        if (! is_string($xml) || $xml === '') {
            return null;
        }

        $spaced = preg_replace('#</w:p>|<w:br\s*/?>|<w:tab\s*/?>#', "\n", $xml);

        return [
            'body' => html_entity_decode(strip_tags((string) ($spaced ?? $xml)), ENT_QUOTES | ENT_XML1, 'UTF-8'),
            'source' => self::SOURCE_WORD,
        ];
    }

    /**
     * A workbook's cells, sheet by sheet.
     *
     * Values and not formulas: `=B2*C2` is what the file holds and "1,430" is
     * what somebody is searching for. Read-only and data-only, because a style
     * nobody will render is the expensive half of opening a spreadsheet.
     *
     * @return array{body: string, source: string}|null
     */
    private function sheet(string $path): ?array
    {
        if (! class_exists(\PhpOffice\PhpSpreadsheet\IOFactory::class)) {
            return null;
        }

        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);

        $book = $reader->load($path);
        $lines = [];

        foreach ($book->getAllSheets() as $sheet) {
            $lines[] = $sheet->getTitle();

            foreach ($sheet->toArray(null, true, false, false) as $row) {
                $cells = array_filter(
                    array_map(fn ($cell) => is_scalar($cell) ? trim((string) $cell) : '', $row),
                    fn (string $cell) => $cell !== '',
                );

                if ($cells !== []) {
                    $lines[] = implode(' ', $cells);
                }
            }
        }

        $book->disconnectWorksheets();

        return ['body' => implode("\n", $lines), 'source' => self::SOURCE_SHEET];
    }

    /**
     * A PDF through `pdftotext`, and a **scanned** one through OCR instead.
     *
     * The second half is the one worth stating: a PDF produced by a scanner is
     * a sequence of pictures, so `pdftotext` returns a page count's worth of
     * whitespace and nothing else. Reporting that as "this document has no
     * text" is exactly wrong for the files an office has most of — the ones it
     * scanned — so a near-empty answer falls through to OCR rather than being
     * believed. `MIN_PDF_CHARACTERS` is the line, and it is deliberately low:
     * a real document with forty characters in it is a cover sheet, and OCRing
     * one costs a few seconds and no correctness.
     *
     * @return array{body: string, source: string}|null
     */
    private function pdf(string $path): ?array
    {
        $text = $this->run(['pdftotext', '-q', '-enc', 'UTF-8', '-l', '20', $path, '-']);

        if ($text !== null && strlen(trim($text)) >= 40) {
            return ['body' => $text, 'source' => self::SOURCE_PDF];
        }

        return $this->ocr($path);
    }

    /**
     * OCR, through `tesseract`.
     *
     * It is the one extractor whose output is a **guess**, which is why it has
     * a source of its own: a search that found a document through OCR found it
     * through a transcription nobody has checked, and the screen says so.
     *
     * `tesseract` reads PDFs as well as pictures where it was built with
     * Leptonica's PDF support, and simply fails where it was not — which is the
     * same answer as "no text", and the reason every extractor here is allowed
     * to fail.
     *
     * @return array{body: string, source: string}|null
     */
    private function ocr(string $path): ?array
    {
        $text = $this->run(['tesseract', $path, 'stdout']);

        return $text === null || trim($text) === ''
            ? null
            : ['body' => $text, 'source' => self::SOURCE_OCR];
    }

    /**
     * Run an external program, or answer null.
     *
     * Never through a shell: the argument list is passed as a list, so a
     * filename this application generated is still never interpolated into a
     * command line. A missing program, a non-zero exit and a timeout are one
     * answer, because the caller does nothing different with any of them.
     *
     * @param  list<string>  $command
     */
    private function run(array $command): ?string
    {
        try {
            $process = new Process($command);
            $process->setTimeout(self::TIMEOUT);
            $process->run();

            return $process->isSuccessful() ? $process->getOutput() : null;
        } catch (ProcessFailedException|Throwable) {
            return null;
        }
    }

    /**
     * Collapse whitespace and bound the length.
     *
     * Invalid UTF-8 is dropped rather than stored: `longText` is `utf8mb4` and a
     * byte sequence that is not UTF-8 would fail the insert, which would turn
     * one unreadable file into a failed upload.
     */
    private function tidy(string $text): string
    {
        $clean = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $clean = preg_replace('/[ \t\x{00A0}]+/u', ' ', $clean) ?? $clean;
        $clean = preg_replace('/\s*\n\s*/u', "\n", $clean) ?? $clean;
        $clean = trim($clean);

        return mb_substr($clean, 0, self::MAX_CHARACTERS);
    }
}
