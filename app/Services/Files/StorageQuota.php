<?php

namespace App\Services\Files;

use App\Models\File;
use App\Models\FileVersion;
use App\Models\UploadSetting;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * What one account may occupy, and what it occupies now.
 *
 * The limit is an administrator's number and the usage is a fact about the
 * store, so both are answered here and nowhere else — a second count of
 * somebody's storage is how a bar on one screen comes to disagree with the
 * refusal on another.
 *
 * **Usage counts every byte the account is responsible for, trash included.**
 * That is the decision worth understanding, because the comfortable one is
 * wrong: counting only live files makes the trash a place to keep things for
 * free, so a quota is evaded by deleting rather than by tidying, and the disk
 * the number is supposed to describe fills up anyway. Counting it is also what
 * makes the remedy legible — emptying the trash is the one act that visibly
 * gives the space back, and the refusal says so.
 *
 * Superseded versions count for the same reason: they are bytes on the disk
 * that only this account's history keeps alive. Nothing prunes a version by
 * design, so a quota that ignored them would be a number that silently stops
 * describing the store the moment anybody replaces a file twice.
 *
 * Zero means **no ceiling**, everywhere — on the policy row and on an account's
 * own override. A column default read as "may store nothing" would make an
 * unconfigured number the most obstructive setting in the application, which is
 * the same argument the backup retention window already makes about zero.
 */
class StorageQuota
{
    /**
     * The ceiling in bytes, or 0 for none.
     *
     * The account's own column wins when it is set, **including when it is set
     * to 0**: that is an administrator saying "this one account is unlimited",
     * which a policy default must not be able to overrule. `null` is the
     * ordinary state and means "whatever the office says".
     */
    public function limitFor(User $user): int
    {
        if ($user->storage_quota_bytes !== null) {
            return max(0, (int) $user->storage_quota_bytes);
        }

        return max(0, (int) UploadSetting::current()->default_quota_bytes);
    }

    /**
     * Every byte on disk this account is responsible for.
     *
     * `withTrashed()` on both halves — see the class comment. Two sums rather
     * than a join, because `file_versions` has no owner of its own and reaching
     * it through `whereHas` would apply the file's soft-delete scope and drop
     * the versions of a trashed file, which are exactly the bytes a trash
     * sitting on somebody's quota consists of.
     */
    public function usedBy(User $user): int
    {
        $files = (int) File::query()
            ->withTrashed()
            ->where('user_id', $user->id)
            ->sum('size_bytes');

        $versions = (int) FileVersion::query()
            ->whereIn(
                'file_id',
                File::query()->withTrashed()->where('user_id', $user->id)->select('id'),
            )
            ->sum('size_bytes');

        return $files + $versions;
    }

    /**
     * What is left, or null where there is no ceiling.
     *
     * Floored at zero: an account that was over its quota before the number was
     * lowered has no negative amount of room, it has none.
     */
    public function remainingFor(User $user): ?int
    {
        $limit = $this->limitFor($user);

        return $limit > 0 ? max(0, $limit - $this->usedBy($user)) : null;
    }

    /**
     * Refuse a write that would put the account over.
     *
     * A `ValidationException` rather than a 403, because this is the same kind
     * of answer `UploadPolicy` gives — the request is well-formed and the file
     * is permitted, it simply will not fit — and it has to land on the form the
     * person is looking at.
     *
     * The message says what the remedy is. "Quota exceeded" is a fact the
     * reader can do nothing with; the trash is usually where their room has
     * gone, and only they can empty it.
     */
    public function assertCanStore(User $user, int $bytes, string $field = 'files'): void
    {
        $limit = $this->limitFor($user);

        if ($limit <= 0 || $bytes <= 0) {
            return;
        }

        $used = $this->usedBy($user);

        if ($used + $bytes <= $limit) {
            return;
        }

        $remaining = max(0, $limit - $used);

        throw ValidationException::withMessages([
            $field => 'This would take you past your '.self::readable($limit).' storage allowance — '
                .self::readable($used).' is already in use'
                .($remaining > 0 ? ', leaving '.self::readable($remaining).'.' : '.')
                .' Emptying your trash frees space; deleted files still count.',
        ]);
    }

    /**
     * What a page is told, so it can draw a bar and say the same numbers the
     * refusal would.
     *
     * @return array{used: int, limit: int|null, remaining: int|null, percent: int|null, used_label: string, limit_label: string|null, remaining_label: string|null}
     */
    public function summaryFor(User $user): array
    {
        $limit = $this->limitFor($user);
        $used = $this->usedBy($user);

        return [
            'used' => $used,
            'limit' => $limit > 0 ? $limit : null,
            'remaining' => $limit > 0 ? max(0, $limit - $used) : null,
            // Capped at 100 so a bar drawn from it cannot overflow its track
            // for an account that was over before the number was lowered.
            'percent' => $limit > 0 ? min(100, (int) round($used / $limit * 100)) : null,
            'used_label' => self::readable($used),
            'limit_label' => $limit > 0 ? self::readable($limit) : null,
            'remaining_label' => $limit > 0 ? self::readable(max(0, $limit - $used)) : null,
        ];
    }

    public static function readable(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }

        foreach (['B' => 1, 'KB' => 1024, 'MB' => 1024 ** 2, 'GB' => 1024 ** 3, 'TB' => 1024 ** 4] as $unit => $scale) {
            if ($bytes < $scale * 1024 || $unit === 'TB') {
                $value = $bytes / $scale;

                return ($unit === 'B' ? (string) (int) $value : rtrim(rtrim(number_format($value, 1), '0'), '.'))
                    .' '.$unit;
            }
        }

        return $bytes.' B';
    }
}
