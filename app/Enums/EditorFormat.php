<?php

namespace App\Enums;

use App\Services\Documents\SpreadsheetConverter;
use App\Services\Documents\WordDocumentConverter;
use App\Support\FileTypes;

/**
 * What the document editor holds while somebody is editing.
 *
 * Three values, and the distinction is not cosmetic: it decides what
 * `file_edit_drafts.body` means, which editor the page mounts, and how a
 * commit turns that body back into bytes.
 *
 * - `Html` is a sanitised body fragment, the subset in `App\Support\EditorHtml`.
 *   A `.docx` is read into it and written back out of it, which is a
 *   conversion with real losses — see `WordDocumentConverter`.
 * - `Sheet` is a workbook as a grid, the subset in `App\Support\EditorGrid`.
 *   A `.xlsx` is read into it and written back out of it, with the same real
 *   losses and for the same reason — see `SpreadsheetConverter`.
 * - `Text` is the file's own characters, unchanged. A `.txt` or `.md` round
 *   trips **exactly**, so the editor is the file rather than a reading of it.
 *
 * A column rather than something derived from the extension at read time,
 * because a replacement is free to change a file's format: a draft typed
 * against the `.docx` that was current this morning must not be re-read as
 * plain text because somebody has since made the file a `.txt`.
 */
enum EditorFormat: string
{
    case Html = 'html';
    case Sheet = 'sheet';
    case Text = 'text';

    /**
     * Which editor these bytes open in, or null for a file the editor cannot
     * hold.
     *
     * This is the **one** place editability is decided. A page asking the
     * question itself is a page deciding whether a format somebody will lose
     * work in is offered, and the honest refusal — a file that opens
     * read-only, or not at all — has to be the same answer everywhere it is
     * asked: on the preview descriptor, on the route, and in the commit.
     *
     * Legacy `.doc` and `.xls` are deliberately absent: they are OLE2
     * containers and nothing here reads one. `.xlsm` is absent for a
     * different and sharper reason — a macro workbook re-written without its
     * macros is a working file turned into a broken one, and the loss is
     * invisible until somebody presses the button that is no longer there.
     */
    public static function forExtension(string $extension): ?self
    {
        $extension = strtolower($extension);

        return match (true) {
            in_array($extension, WordDocumentConverter::EXTENSIONS, true) => self::Html,
            in_array($extension, SpreadsheetConverter::EXTENSIONS, true) => self::Sheet,
            FileTypes::isPlainText($extension) => self::Text,
            default => null,
        };
    }

    /** What the editor tells somebody about the fidelity of their save. */
    public function isExact(): bool
    {
        return $this === self::Text;
    }

    public function label(): string
    {
        return match ($this) {
            self::Html => 'Word document',
            self::Sheet => 'Workbook',
            self::Text => 'Plain text',
        };
    }
}
