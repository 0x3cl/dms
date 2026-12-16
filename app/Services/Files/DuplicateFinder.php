<?php

namespace App\Services\Files;

use App\Models\File;
use App\Models\User;
use App\Services\Access\AccessResolver;
use Illuminate\Support\Collection;

/**
 * The same bytes, filed more than once.
 *
 * `files.checksum` is a sha256 written on every upload, every version and
 * every copy, and `create_storage_tables` puts an **index** on it — so this
 * application has been paying to compute and store the one fact that answers
 * "has this already been filed?" since the file manager landed, and reading
 * it nowhere. That is what makes this feature cheap: nothing is computed, a
 * column is finally asked a question.
 *
 * Two decisions are load-bearing.
 *
 * **A match is resolved before it is reported.** "These bytes are already
 * filed as PTRI-20261103-0007, by Dela Cruz" is a disclosure about a document
 * — its code, its owner and its existence — so every candidate goes through
 * `scopeVisible()`, the same rule the listing uses. Somebody who re-uploads a
 * confidential document they are not party to is told nothing, which is the
 * right answer: the alternative turns an upload box into an oracle for
 * whether a given file is in the register.
 *
 * **A duplicate is a warning and never a refusal.** Two offices filing the
 * same circular, a document re-filed under a corrected type, a scan taken
 * into a shared folder — all of these are legitimate, and all of them produce
 * identical bytes. Refusing would make the system wrong about the office
 * rather than the office wrong about the system. What it costs to be wrong in
 * the other direction is one line of text nobody has to act on.
 *
 * A copy is deliberately *not* excluded. It carries its source's checksum by
 * design, it occupies its own bytes on disk, and "this folder holds a copy of
 * something you already have" is exactly what somebody tidying storage wants
 * to be told.
 */
final class DuplicateFinder
{
    /** How many matches a warning names before it starts counting instead. */
    public const NAMED = 3;

    public function __construct(private readonly AccessResolver $access) {}

    /**
     * Files sharing this checksum that the viewer may see.
     *
     * @return Collection<int, File>
     */
    public function matchesFor(?string $checksum, User $viewer, ?int $exceptFileId = null): Collection
    {
        if (! filled($checksum)) {
            return collect();
        }

        $query = File::query()->where('checksum', $checksum);

        if ($exceptFileId !== null) {
            $query->whereKeyNot($exceptFileId);
        }

        return $this->access->scopeVisible($query, $viewer)
            ->with(['document:id,file_id,code,title', 'folder:id,name'])
            ->orderBy('created_at')
            ->limit(50)
            ->get();
    }

    /**
     * The sentence an upload is answered with, or null when there is nothing
     * to say.
     *
     * One place rather than one per upload door, so the register and My Files
     * cannot come to word this differently — and so that a third door added
     * later gets it by calling the same method.
     */
    public function noticeFor(File $file, User $viewer): ?string
    {
        $matches = $this->matchesFor($file->checksum, $viewer, $file->id);

        if ($matches->isEmpty()) {
            return null;
        }

        $named = $matches->take(self::NAMED)->map(function (File $match): string {
            $code = $match->document?->code;

            return $code ? $match->name.' ('.$code.')' : $match->name;
        })->all();

        $rest = $matches->count() - count($named);

        return 'Identical bytes are already filed as '
            .implode(', ', $named)
            .($rest > 0 ? ' and '.$rest.' other'.($rest === 1 ? '' : 's') : '')
            .'. Nothing was stopped — this is only so you know.';
    }

    /**
     * Groups of identical files, largest reclaimable first.
     *
     * Grouped in SQL over the index rather than read out and folded in PHP:
     * the question is "which checksums occur more than once", and a store of
     * any size makes that a scan either way — but only one of the two brings
     * every row into memory to do it.
     *
     * `$everyone` is the administrator's read across other people's storage,
     * and it is the caller's job to have checked `files.manage` — the scope
     * below would grant it silently, which is the one thing a listing must
     * not decide for itself.
     *
     * @return array<int, array{checksum: string, size_bytes: int, count: int, reclaimable: int, files: Collection<int, File>}>
     */
    public function groupsFor(User $viewer, bool $everyone, int $limit = 50): array
    {
        $base = fn () => $everyone
            ? File::query()
            : File::query()->where('user_id', $viewer->id);

        $groups = $base()
            ->whereNotNull('checksum')
            ->selectRaw('checksum, max(size_bytes) as size_bytes, count(*) as copies')
            ->groupBy('checksum')
            ->havingRaw('count(*) > 1')
            ->orderByRaw('max(size_bytes) * (count(*) - 1) desc')
            ->limit($limit)
            ->get();

        if ($groups->isEmpty()) {
            return [];
        }

        $files = $base()
            ->whereIn('checksum', $groups->pluck('checksum'))
            ->with(['document:id,file_id,code,title', 'folder:id,name', 'owner:id,name,deleted_at'])
            ->orderBy('created_at')
            ->get()
            ->groupBy('checksum');

        return $groups->map(function ($group) use ($files): array {
            $held = $files->get($group->checksum, collect());
            $size = (int) $group->size_bytes;
            $copies = (int) $group->copies;

            return [
                'checksum' => $group->checksum,
                'size_bytes' => $size,
                'count' => $copies,
                // What deleting all but one would give back. The first copy is
                // not waste — somebody has to be able to open the file.
                'reclaimable' => $size * max(0, $copies - 1),
                'files' => $held,
            ];
        })->all();
    }
}
