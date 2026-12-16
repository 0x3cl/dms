<?php

namespace App\Services\Files;

use App\Models\File;
use App\Models\FileText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeping the text index in step with the bytes.
 *
 * Two jobs, and the second is the reason the first is worth doing: write the
 * text when a file arrives, and let a search read it.
 *
 * **Indexing never fails an upload.** Every call is wrapped, for the same
 * reason `Realtime::announce()` and `Notifier::send()` are: this runs
 * synchronously inside the request that stored the file — nothing here is
 * `ShouldQueue`, because a queued index on an install with no supervised
 * worker is an index that is never built — so a missing `pdftotext`, a
 * malformed document or a twenty-second OCR that times out would otherwise
 * surface as the *upload* failing after the bytes were written. One seam, at
 * the one place that calls it.
 *
 * **A version is indexed once and never re-read.** `(file_id, version)` is
 * unique, so a replacement adds a row rather than overwriting one — the text a
 * reader searched for last week belongs to the version they downloaded, and a
 * search that only ever knew the current bytes could not tell somebody *which*
 * version said the thing they found.
 */
class TextIndex
{
    public function __construct(
        private readonly TextExtractor $extractor,
        private readonly FileStorage $storage,
    ) {}

    /**
     * Index a file's current version, if it is not indexed already.
     *
     * Returns the row, or null for every ordinary reason there is nothing to
     * index: an unsupported format, a file too large to read, bytes that are
     * gone, or an extractor that found nothing.
     */
    public function index(File $file, bool $force = false): ?FileText
    {
        try {
            return $this->build($file, $force);
        } catch (Throwable $failure) {
            Log::warning('Text indexing failed.', [
                'file' => $file->id,
                'reason' => $failure->getMessage(),
            ]);

            return null;
        }
    }

    private function build(File $file, bool $force): ?FileText
    {
        $version = (int) ($file->version ?: 1);

        $existing = FileText::query()
            ->where('file_id', $file->id)
            ->where('version', $version)
            ->first();

        if ($existing && ! $force) {
            return $existing;
        }

        if (! $this->extractor->handles((string) $file->extension)) {
            return null;
        }

        // The ceiling is about reading, not about storing: see TextExtractor.
        if ((int) $file->size_bytes > TextExtractor::MAX_BYTES) {
            return null;
        }

        $disk = $this->storage->disk();

        if (! $file->storage_path || ! $disk->exists($file->storage_path)) {
            return null;
        }

        /*
         * Extractors read a local path — three of the five shell out to a
         * program that takes a filename — so a file on a remote disk is copied
         * to a scratch path first and removed afterwards, whatever happens.
         */
        $local = $disk->path($file->storage_path);
        $temporary = null;

        if (! is_file($local)) {
            $temporary = tempnam(sys_get_temp_dir(), 'index');
            file_put_contents($temporary, $disk->get($file->storage_path));
            $local = $temporary;
        }

        try {
            $extracted = $this->extractor->extract($local, (string) $file->extension);
        } finally {
            if ($temporary !== null) {
                @unlink($temporary);
            }
        }

        if ($extracted === null) {
            return null;
        }

        return FileText::query()->updateOrCreate(
            ['file_id' => $file->id, 'version' => $version],
            [
                'source' => $extracted['source'],
                'characters' => mb_strlen($extracted['body']),
                'body' => $extracted['body'],
                'extracted_at' => now(),
            ],
        );
    }

    /**
     * Narrow a `files` query to those whose text contains a phrase.
     *
     * `like` rather than `MATCH … AGAINST`, deliberately. A full-text index is
     * what makes this fast and it answers a *different question*: it matches
     * whole words against a stop list and a minimum word length, so a search
     * for "PTRI-2026" or for a three-letter acronym returns nothing while the
     * phrase is plainly in the file. An office searching its own register
     * searches for fragments of codes and names, so the index is there for
     * ordering and for the day a word search is added; the predicate stays
     * substring. The cost is a scan of a table holding one row per indexed
     * version, which is bounded by what is uploaded rather than by what is
     * read.
     *
     * **It is a scope on the files query**, not a query of its own, so every
     * caller's access rules — `scopeVisible()`, ownership, the folder — are
     * already applied. A search that returned file ids and then looked them up
     * would be the second door this application spends its effort not having.
     */
    public function scope(Builder $query, string $term): Builder
    {
        if ($term === '') {
            return $query;
        }

        return $query->whereExists(fn ($exists) => $exists
            ->selectRaw('1')
            ->from('file_texts')
            ->whereColumn('file_texts.file_id', 'files.id')
            ->where('file_texts.body', 'like', '%'.$term.'%'));
    }
}
