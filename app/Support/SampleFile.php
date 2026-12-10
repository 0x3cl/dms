<?php

namespace App\Support;

use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * Plausible files, for seeding a register with something to look at.
 *
 * **The bytes are real, and that is the whole point of this class.** The
 * obvious shortcut is `UploadedFile::fake()->create('x.xlsx', 40)`, which
 * writes forty kilobytes of nothing and names it a spreadsheet. Everything
 * downstream then quietly misbehaves in ways a seeded register exists to
 * surface: `finfo` sniffs `application/octet-stream` rather than the zip
 * every OOXML file actually is, so the upload policy's agreement check is
 * exercised against the wrong answer; `FilePreview` hands the file to a
 * renderer that fails; and the thumbnail generator finds nothing to read.
 * A seeder whose rows cannot be previewed is a seeder that tests the list
 * page and nothing else.
 *
 * So each format here is the smallest genuinely valid document of its kind
 * — a real PDF, a real PNG drawn by GD, and real OOXML packages built with
 * ZipArchive. `ext-zip` and GD are both already required: the first by
 * `ArchiveService`, the second by `QrLabelService`, which picked its
 * library for exactly that reason.
 *
 * This is development tooling. Nothing in the request path uses it.
 */
final class SampleFile
{
    /** What `--type` accepts, `random` aside. */
    public const KINDS = ['pdf', 'img', 'docx', 'excel'];

    /**
     * The bytes and the extension for one sample of the given kind.
     *
     * @return array{extension: string, bytes: string}
     */
    public static function make(string $kind, string $title): array
    {
        return match ($kind) {
            'pdf' => ['extension' => 'pdf', 'bytes' => self::pdf($title)],
            'img' => ['extension' => 'png', 'bytes' => self::png($title)],
            'docx' => ['extension' => 'docx', 'bytes' => self::docx($title)],
            'excel' => ['extension' => 'xlsx', 'bytes' => self::xlsx($title)],
            default => throw new InvalidArgumentException("Unknown sample kind [{$kind}]."),
        };
    }

    /**
     * A one-page PDF.
     *
     * Written out longhand rather than through a library, because the
     * project has no PDF writer and adding one to seed sample data would
     * be a dependency carried by production for the sake of development.
     * The byte offsets in the xref table are measured from the assembled
     * body, so the file stays valid as the title changes its length.
     */
    private static function pdf(string $title): string
    {
        $text = self::ascii($title);

        $stream = "BT /F1 18 Tf 72 720 Td ({$text}) Tj ET";

        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] '
                .'/Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream",
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
        }

        $xref = strlen($pdf);
        $count = count($objects) + 1;

        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf."trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    /**
     * A PNG, drawn by GD — the extension the QR label already depends on.
     *
     * Sized like a scan rather than like a thumbnail, and that is load-bearing
     * rather than cosmetic: `DocumentStampService::MIN_SHORT_EDGE` refuses to
     * stamp a picture whose short edge is under 500 px, because a mark on one
     * either covers the content or is too small to read. A 640×360 sample was
     * under that line, so `--stamp` quietly produced unstamped images — a
     * seeded register that could not exercise the feature it was seeded to
     * show.
     */
    private static function png(string $title): string
    {
        $width = 1280;
        $height = 960;

        $image = imagecreatetruecolor($width, $height);

        if ($image === false) {
            throw new RuntimeException('GD could not create the sample image.');
        }

        // The brand's dark blues, so a seeded register does not look like a
        // test fixture when somebody opens it.
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 10, 107, 184));

        $panel = (int) imagecolorallocate($image, 4, 61, 120);
        imagefilledrectangle($image, 0, $height - 96, $width, $height, $panel);

        $ink = (int) imagecolorallocate($image, 255, 255, 255);
        imagestring($image, 5, 32, $height - 60, self::ascii($title), $ink);

        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();

        imagedestroy($image);

        return $bytes;
    }

    /** A Word document: the smallest OOXML package Word will open. */
    private static function docx(string $title): string
    {
        $body = self::xmlEscape($title);

        return self::zip([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
                .'</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
                .'</Relationships>',
            /*
             * Every Word document has one, and `WordCoverPage` refuses a
             * package without it rather than guessing — which is right, and
             * meant a sample lacking it could not be stamped. A real `.docx`
             * is not a package that happens to open; it is this one.
             */
            'word/_rels/document.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>',
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
                ."<w:p><w:r><w:t>{$body}</w:t></w:r></w:p>"
                .'<w:p><w:r><w:t>Sample document generated for development.</w:t></w:r></w:p>'
                /*
                 * A page size **and its margins**. A section carrying only
                 * `pgSz` is valid OOXML and is not a document anybody has
                 * ever produced: Word writes `pgMar` into every section it
                 * creates, and a renderer that honours the file — which
                 * `docx-preview` does — draws the text hard against all four
                 * edges of the sheet when it is absent. That read as a broken
                 * preview and was a broken *sample*; the fix belongs here
                 * rather than in the renderer, because inventing a margin for
                 * a document that declares none is the renderer deciding how
                 * somebody's document is laid out.
                 *
                 * A4 at 1440 twips — one inch — on every side, which is
                 * Word's own default.
                 */
                .'<w:sectPr><w:pgSz w:w="11906" w:h="16838"/>'
                .'<w:pgMar w:top="1440" w:right="1440" w:bottom="1440" w:left="1440" w:header="708" w:footer="708" w:gutter="0"/>'
                .'</w:sectPr>'
                .'</w:body></w:document>',
        ]);
    }

    /** A workbook with one sheet, through the shared-strings-free inline form. */
    private static function xlsx(string $title): string
    {
        $cell = self::xmlEscape($title);

        return self::zip([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                .'</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                .'</Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
                .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                .'<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                .'</Relationships>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
                ."<row r=\"1\"><c r=\"A1\" t=\"inlineStr\"><is><t>{$cell}</t></is></c></row>"
                .'<row r="2"><c r="A2" t="inlineStr"><is><t>Sample workbook generated for development.</t></is></c></row>'
                .'<row r="3"><c r="A3"><v>1</v></c><c r="B3"><v>2</v></c><c r="C3"><v>3</v></c></row>'
                .'</sheetData></worksheet>',
        ]);
    }

    /**
     * Assemble a zip in a temporary file.
     *
     * `ZipArchive` writes to a path rather than to a string, so there is a
     * file either way; what matters is that it is removed whether or not
     * the write succeeded.
     *
     * @param  array<string, string>  $entries
     */
    private static function zip(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sample-');

        if ($path === false) {
            throw new RuntimeException('Could not open a temporary file for the sample.');
        }

        try {
            $zip = new ZipArchive;

            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not assemble the sample archive.');
            }

            foreach ($entries as $name => $contents) {
                $zip->addFromString($name, $contents);
            }

            $zip->close();

            $bytes = file_get_contents($path);

            if ($bytes === false) {
                throw new RuntimeException('Could not read back the sample archive.');
            }

            return $bytes;
        } finally {
            @unlink($path);
        }
    }

    /** PDF text and GD's bitmap fonts are both Latin-1 only. */
    private static function ascii(string $value): string
    {
        $clean = preg_replace('/[^\x20-\x7E]/', '', $value) ?? '';

        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $clean);
    }

    private static function xmlEscape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
