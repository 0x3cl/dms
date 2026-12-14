<?php

namespace App\Services\Files;

use App\Models\Document;
use App\Models\File;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The only place a storage path is built.
 *
 * Every path is `{section}/{YYYY}/{MM}/{name this application generated}`.
 * Three sections, named after what they hold:
 *
 *     files/2026/11/0H7k…Pd.pdf             the bytes of a file
 *     files/2026/11/0H7k…Pd-thumb.webp      its thumbnail
 *     files/2026/11/0H7k…Pd-v2.pdf          its second version, beside the first
 *     files/2026/11/MEMO-20261103-0004.png  its document's QR label
 *     tmp/zip-…                             scratch, owned by nobody for long
 *
 * **Nothing a user supplied ever reaches the filesystem**, and in particular
 * no uploaded filename: the stem is a `public_id` this application generated,
 * or a tracking code it issued. That is the whole defence against path
 * traversal and filename collision, and it is structural rather than a
 * filter — there is no input to sanitise, because there is no input. It is
 * also why extracting a zip is safe: an archive entry never chooses where its
 * bytes land.
 *
 * ## Why a date, and why it replaced a hash shard
 *
 * A path has two jobs. It has to spread files over enough directories that no
 * single one becomes slow to list, and it has to be something a person can
 * stand in front of with a shell at two in the morning. The first scheme —
 * `{first two characters of public_id}/{public_id}.{ext}` — did the first job
 * and actively prevented the second: 2,250 directories of two files each,
 * named after nothing, with no way to ask "what came in last month", "how
 * fast is this growing" or "what can be archived" short of a database query
 * joined against a directory walk. Every byte in the system, of every kind,
 * also sat in one undifferentiated namespace.
 *
 * A date does both jobs. It bounds a directory the way a hash does — an
 * office filing a thousand documents a month puts a thousand files in a
 * month's directory, which is nothing — and it is the single most useful
 * thing to know about a file you are looking at on disk. `du -sh
 * files/2026/*` is a growth chart. A month is a backup unit and an archive
 * unit. And it is **immutable**: a row's `created_at` never changes, where
 * anything derived from ownership or foldering would have to be rewritten
 * every time somebody moved a file or an account was handed over.
 *
 * A file's versions and its thumbnails all take the **file's own** date, not
 * the date they were written, so everything one file occupies on disk is
 * still one directory listing — the property the hash shard had, kept.
 *
 * ## The two rules that keep this honest
 *
 * **Derive on write, read from the column.** This class decides where the
 * *next* write goes; `files.storage_path` and `file_versions.storage_path`
 * are the only authority at read time. A version's extension may differ from
 * its file's current one, and recomputing a path from the wrong extension
 * points at bytes that are not there. It is also what lets a layout change
 * like this one be a migration rather than a rewrite.
 *
 * **Every path derives from a row**, which is why each method takes a `File`
 * or a `Document` rather than loose strings. A caller holding only a
 * `public_id` cannot know the date, and a path scheme that can be half-known
 * is one that silently answers with the wrong directory.
 *
 * `files:reorganize` moves what is already on disk into this layout.
 */
class FilePathFactory
{
    /**
     * Everything a file is: its bytes, its versions, its thumbnails and —
     * since it is one of them — its document's QR label.
     */
    public const FILES = 'files';

    /** Scratch space: real files that belong to one request and no row. */
    public const TMP = 'tmp';

    /** Every section, for the sweepers that need to know what is managed. */
    public const SECTIONS = [self::FILES, self::TMP];

    /** Where labels sat before they joined their files. */
    public const LEGACY_LABELS = 'labels';

    public function for(File $file): string
    {
        return $this->forVersion($file, (int) ($file->version ?? 1), (string) $file->extension);
    }

    /** Where version `$version` of this file's bytes belong. */
    public function forVersion(File $file, int $version, string $extension): string
    {
        return $this->in(self::FILES, $file->created_at)
            .'/'.$file->public_id.$this->versionSegment($version).$this->normalizeExtension($extension);
    }

    /** The thumbnail beside its file, in the same directory. */
    public function thumbnailFor(File $file): string
    {
        return $this->thumbnailForVersion($file, (int) ($file->version ?? 1));
    }

    /**
     * A thumbnail per version, which is not tidiness.
     *
     * At one shared path a replacement would overwrite it, and every
     * superseded image in the history list would then render the *newest*
     * picture — a quiet lie in exactly the screen the history exists for. Per
     * version, a replacement invalidates nothing and only the new current
     * version needs generating.
     */
    public function thumbnailForVersion(File $file, int $version): string
    {
        return $this->in(self::FILES, $file->created_at)
            .'/'.$file->public_id.$this->versionSegment($version).'-thumb.webp';
    }

    /**
     * An image placed in a document by the editor — **beside the bytes it
     * will be written into**.
     *
     * The same directory as the file's own bytes, its versions and its
     * thumbnails, taking the **file's** month rather than the month the image
     * was pasted, for the reason every other artefact here does: everything
     * one file occupies on disk stays one directory listing, which is what
     * makes a month a backup unit and an archive unit.
     *
     * The stem names both rows — the file it belongs to and the image itself
     * — so a directory listing says which document an orphan came from
     * without a join, and two images in one document cannot collide. No part
     * of it comes from the upload: the name somebody's camera chose survives
     * as metadata and never as a path, which is the property that makes the
     * whole scheme safe rather than sanitised.
     */
    public function editorImageFor(File $file, string $imagePublicId, string $extension): string
    {
        return $this->in(self::FILES, $file->created_at)
            .'/'.$file->public_id.'-img-'.$imagePublicId.$this->normalizeExtension($extension);
    }

    /**
     * A document's QR label — **in the same directory as the bytes it
     * labels**.
     *
     * It had a section of its own, and that was the wrong cut. A label is
     * not a kind of storage, it is one of the things a tracked file
     * consists of: a sticker for the folder the bytes are in. Filed apart,
     * answering "what does this document occupy on disk" meant two
     * directories and a join, and deleting, archiving or restoring one
     * month's filing meant remembering the second place — which is exactly
     * how the label came to be the one artefact a purge forgot.
     *
     * So it takes the **file's** date, not the document's, for the same
     * reason a version and a thumbnail do: a file tracked from My Files
     * weeks after it was uploaded would otherwise have its label in a
     * different month from its bytes, and the one-directory property is the
     * whole point. A document with no file left falls back to its own date.
     *
     * The **file name** stays bare — `{CODE}.png`, exactly as
     * `documents.qr_code_path` has always stored it — because that column is
     * the lookup key `downloadQr()` matches a requested name against before
     * it touches the disk, and it travels as a single URL segment. Only the
     * directory is derived, so the guard, the route and every stored row are
     * unchanged by the move. It cannot collide with the bytes beside it: a
     * `public_id` is 26 characters with no hyphen, a tracking code is not.
     */
    public function labelFor(Document $document): string
    {
        $when = $document->file?->created_at ?? $document->created_at;

        return $this->in(self::FILES, $when).'/'.$this->labelName($document);
    }

    /**
     * Where this label sat before, newest first.
     *
     * A deployment that has not run `files:reorganize` still has its labels
     * in one of these, and the sweeps and the download route both have to
     * keep seeing them until it has.
     *
     * @return list<string>
     */
    public function legacyLabelsFor(Document $document): array
    {
        $name = $this->labelName($document);

        return [
            $this->in(self::LEGACY_LABELS, $document->created_at).'/'.$name,
            'qrcodes/'.$name,
        ];
    }

    /** The bare file name a label is stored and served under. Never a title. */
    public function labelName(Document $document): string
    {
        return basename((string) ($document->qr_code_path ?: $document->code.'.png'));
    }

    /**
     * A scratch path, which belongs to one request and to no row.
     *
     * On the managed disk rather than beside it, so that it is swept by the
     * same housekeeping as everything else and — the reason this moved —
     * redirected by `Storage::fake()`. It used to be built with
     * `storage_path()` directly, which the fake cannot intercept, so every
     * test run wrote real archives into a developer's `storage/` and left
     * them there: 713 of them, when this was found.
     */
    public function scratch(string $prefix, string $extension = 'zip'): string
    {
        return self::TMP.'/'.$prefix.'-'.Str::random(32).$this->normalizeExtension($extension);
    }

    /** `{section}/{YYYY}/{MM}`, with today standing in for a row with no date. */
    private function in(string $section, ?Carbon $at): string
    {
        $when = $at ?? Carbon::now();

        return $section.'/'.$when->format('Y').'/'.$when->format('m');
    }

    /** Empty for version 1: a file with no history reads as one file. */
    private function versionSegment(int $version): string
    {
        return $version > 1 ? "-v{$version}" : '';
    }

    /**
     * An extension is kept only so the stored object has a recognisable tail;
     * it is never trusted and never used to decide a content type. Anything
     * that is not plainly alphanumeric is dropped rather than escaped, because
     * a path component here has no legitimate reason to contain anything else.
     */
    private function normalizeExtension(string $extension): string
    {
        $clean = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $extension) ?? '');

        return $clean === '' ? '' : '.'.substr($clean, 0, 16);
    }
}
