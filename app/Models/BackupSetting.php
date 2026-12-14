<?php

namespace App\Models;

use App\Services\Backups\BackupArchive;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The backup schedule — **one row**, for the whole application.
 *
 * A singleton like {@see UploadSetting}, and for the same reason: when archives
 * are taken is one office decision, not one per module. Deliberately *not*
 * cached, which is the one place it parts company with the upload policy — this
 * row is read once a minute by one console command rather than on every
 * request, so a cache would buy nothing and could serve a stale schedule to the
 * scheduler for an hour after somebody changed it.
 *
 * ## Due-ness, and why it is not "has the clock struck one of my times"
 *
 * The naive reading of a schedule is to fire when the current minute matches a
 * saved time. That loses a backup whenever the scheduler misses a tick — a
 * reboot, a deploy, a `withoutOverlapping` lock held by the previous run — and
 * those are precisely the days somebody wants a backup from.
 *
 * So {@see isDueAt()} compares `last_run_at` against the **latest already-passed**
 * time of the day instead. Two consequences, both wanted: a tick after an
 * afternoon of downtime produces **one** run rather than one per missed slot,
 * and moving a time later in the day schedules a fresh run rather than
 * swallowing it.
 */
class BackupSetting extends Model
{
    /** @var list<string> */
    public const FREQUENCIES = ['daily', 'weekly', 'monthly'];

    /**
     * How many times of day one schedule may ask for.
     *
     * Capped rather than open because backups minutes apart archive the same
     * data twice: the cost is real — a dump and a zip of the whole store — and
     * the second copy answers no question the first did not.
     */
    public const MAX_TIMES = 3;

    /** Retention off. Nothing is ever pruned by age. */
    public const KEEP_FOREVER = 0;

    protected $fillable = [
        'is_enabled', 'frequency', 'targets', 'weekdays', 'month_days',
        'times', 'keep_for_days', 'updated_by_id', 'updated_by_name',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'targets' => 'array',
        'weekdays' => 'array',
        'month_days' => 'array',
        'times' => 'array',
        'keep_for_days' => 'integer',
        'last_run_at' => 'datetime',
    ];

    /**
     * The one row, or an unsaved default for an install that has not been
     * seeded. Never null, so no caller has to branch — and the default is
     * disabled, which is the conservative answer.
     */
    public static function current(): self
    {
        return self::query()->orderBy('id')->first() ?? new self([
            'is_enabled' => false,
            'frequency' => 'daily',
            'targets' => ['database', 'files'],
            'times' => ['02:00'],
            'keep_for_days' => 30,
        ]);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_id');
    }

    /**
     * The targets this schedule asks for, narrowed to the ones that exist.
     *
     * Narrowed rather than trusted because the column is json: a target removed
     * from the application in a later version would otherwise be dispatched to a
     * creator that is no longer there.
     *
     * @return list<string>
     */
    public function scheduledTargets(): array
    {
        return array_values(array_intersect(
            BackupArchive::TARGETS,
            $this->targets ?? ['database'],
        ));
    }

    /** Whether archives are pruned by age at all. */
    public function prunesByAge(): bool
    {
        return ($this->keep_for_days ?? 0) > self::KEEP_FOREVER;
    }

    /**
     * Whether an automatic backup should run at the given moment: on a
     * scheduled day, once one of today's saved times has passed, and no run has
     * been queued since that time.
     */
    public function isDueAt(CarbonInterface $moment): bool
    {
        if (! $this->is_enabled || ! $this->runsOnDayOf($moment)) {
            return false;
        }

        $dueAt = $this->latestPassedTimeOn($moment);

        return $dueAt !== null
            && ($this->last_run_at === null || $this->last_run_at->lessThan($dueAt));
    }

    /**
     * Whether the moment's own day is one the schedule covers.
     *
     * Weekly runs on each selected weekday (0 = Sunday … 6 = Saturday, matching
     * Carbon). Monthly runs on each selected day of the month, and a day past
     * the month's end runs on its **last** day instead — day 31 runs on 30
     * April, because a schedule that silently skips four months of the year is
     * not what anybody chose.
     */
    private function runsOnDayOf(CarbonInterface $moment): bool
    {
        return match ($this->frequency) {
            'weekly' => in_array($moment->dayOfWeek, $this->weekdays ?? [], true),
            'monthly' => collect($this->month_days ?? [])
                ->contains(fn (int $day): bool => min($day, $moment->daysInMonth) === $moment->day),
            default => true,
        };
    }

    /**
     * The next moment this schedule describes a run at, or null when it
     * describes none.
     *
     * Walked forward a day at a time rather than solved, because the three
     * frequencies already state which days they fall on in `runsOnDayOf()` and
     * a closed-form answer would be a second statement of that — the kind that
     * agrees for daily and disagrees about the 31st of February. Bounded at a
     * year and change, so a schedule enabled with no day ticked answers null
     * instead of looping.
     *
     * It is a **projection of the saved schedule**, not a promise: whether a
     * cron and a worker exist to honour it is what `BackupPrerequisites` says.
     */
    public function nextRunAfter(CarbonInterface $moment): ?CarbonInterface
    {
        if (! $this->is_enabled) {
            return null;
        }

        $times = collect($this->times ?: ['00:00'])->sort()->values();

        for ($offset = 0; $offset <= 366; $offset++) {
            $day = $moment->copy()->addDays($offset)->startOfDay();

            if (! $this->runsOnDayOf($day)) {
                continue;
            }

            foreach ($times as $time) {
                $at = $day->copy()->setTimeFromTimeString($time)->startOfMinute();

                if ($at->greaterThan($moment)) {
                    return $at;
                }
            }
        }

        return null;
    }

    /**
     * The most recent saved time to fall on or before the moment, on the
     * moment's own date, or null while none of them has arrived yet.
     */
    private function latestPassedTimeOn(CarbonInterface $moment): ?CarbonInterface
    {
        return collect($this->times ?: ['00:00'])
            ->map(fn (string $time): CarbonInterface => $moment->copy()->setTimeFromTimeString($time)->startOfMinute())
            ->reject(fn (CarbonInterface $scheduledAt): bool => $moment->lessThan($scheduledAt))
            ->sort()
            ->last();
    }
}
