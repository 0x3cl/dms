<?php

namespace App\Support;

use Closure;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A report, as a file somebody can open in a spreadsheet.
 *
 * The two screens this serves — the download register and the activity trail
 * — are the ones an office is asked to produce *evidence* from, and until now
 * the only way out of either was a screenshot. What an auditor wants is the
 * rows.
 *
 * ## It is streamed, and the rows are written as they are read
 *
 * Both tables grow without bound and neither is ever pruned — that is the
 * whole point of an audit trail — so building the file in memory is a feature
 * that works for a year and then takes the server down on the day somebody
 * actually needs it. The callback is handed a writer and pulls rows with
 * `lazyById()`, so peak memory is one chunk whatever the answer's size.
 *
 * ## The byte order mark is not decoration
 *
 * Excel on Windows reads a BOM-less UTF-8 CSV as the system's legacy
 * code page, which turns every accented name in an office directory into
 * mojibake — in a document whose purpose is to be read as a record of who did
 * what. Three bytes fix it, and no other reader is harmed by them.
 *
 * ## Nothing here decides what may be exported
 *
 * This writes whatever it is given. Every caller is behind the same
 * `permission:` middleware as the screen it exports, and asks the same query
 * builder that screen asks — an export that re-derived its own rows would be
 * a second answer to "what may this person see", which is the thing this
 * codebase keeps collapsing into one.
 */
final class CsvStream
{
    /**
     * @param  list<string>  $headings
     * @param  Closure(Closure(array<int, mixed>): void): void  $rows  writes each row through the callable it is given
     */
    public static function download(string $filename, array $headings, Closure $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headings, $rows): void {
            $handle = fopen('php://output', 'wb');

            // UTF-8 BOM. See above — this is for Excel and costs every other
            // reader nothing.
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, $headings);

            $rows(function (array $row) use ($handle): void {
                fputcsv($handle, array_map(self::cell(...), $row));
            });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            // Nothing here may sit in a shared cache: these rows are an audit
            // record scoped to one reader's grant.
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * One cell, defused.
     *
     * A spreadsheet treats a leading `=`, `+`, `-` or `@` as the start of a
     * formula, so a document somebody titled `=cmd|...` becomes an executable
     * cell in a file an administrator opens — the CSV injection that every
     * "export to Excel" feature ships with. The value is prefixed with a tab,
     * which every spreadsheet reads as "this is text" and no reader of the
     * raw file is confused by.
     *
     * It is applied here rather than at each call site for the reason every
     * other rule in this application lives in one place: a column added later
     * must not have to remember.
     */
    private static function cell(mixed $value): string
    {
        $value = match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'yes' : 'no',
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s'),
            default => (string) $value,
        };

        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "\t".$value : $value;
    }
}
