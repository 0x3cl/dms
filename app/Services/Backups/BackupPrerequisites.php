<?php

namespace App\Services\Backups;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Whether this installation can actually take a backup.
 *
 * Four things have to be true and none of them is a database row: `mysqldump`
 * on the worker's PATH, a supervised queue worker, a `schedule:run` cron, and a
 * writable storage directory. Miss any one and the module fails in a way that
 * looks like a bug — a run that sits at "queued" for ever, a schedule that never
 * fires, a dump that dies with "command not found".
 *
 * ## Why this exists at all, and why it is sixty lines
 *
 * PROCMIS answers this with a 948-line `SetupCheckService` covering every
 * subsystem it has. Porting that for four checks would be dead code pretending
 * to be capability — the same judgement the tutorials port already made about
 * PROCMIS's sample-data pages.
 *
 * ## Three surfaces, because the three failures are noticed at three moments
 *
 * - **The page**, as an amber strip above the schedule. Amber and not rose: a
 *   missing cron is a configuration answer, not a fault, and painting an
 *   unconfigured install as broken is what teaches people to ignore the strip.
 * - **`php artisan backups:doctor`**, which is where a deploy script looks.
 * - **The job**, which throws a sentence naming the fix, so a run that fails
 *   anyway says why on its own row.
 *
 * ## Unknown is a third answer, and it is not a failure
 *
 * The worker and the scheduler report themselves by writing a cache key every
 * minute, so "has either ever reported" has three answers rather than two:
 * recently, a while ago, or **never**. Never is the ordinary state of a freshly
 * deployed install in its first minute, and the permanent state of one running
 * `CACHE_STORE=array`, where nothing survives the request that wrote it.
 *
 * So it reads as unknown rather than as missing, and the wording says what is
 * known — nothing has reported — rather than guessing which of the two it is. A
 * check that cries wolf on a perfectly healthy install is one nobody reads when
 * the daemon really is down, which is the reasoning that gave the realtime lamp
 * its amber state.
 */
class BackupPrerequisites
{
    public const WORKER_HEARTBEAT = 'backups:worker-heartbeat';

    public const SCHEDULER_HEARTBEAT = 'backups:scheduler-heartbeat';

    /**
     * A heartbeat older than this is treated as absent.
     *
     * Five minutes rather than two: both are written every minute, and a worker
     * busy with a 25-minute Drive upload is not writing anything in the
     * meantime. Generous enough that a working install is never reported as
     * broken, which is the failure mode that matters here.
     */
    private const HEARTBEAT_GRACE_SECONDS = 300;

    public function __construct(private readonly BackupArchive $archive) {}

    /**
     * Every check, shaped for the page and for the console alike.
     *
     * @return array<string, array{ok: bool|null, label: string, detail: string}>
     */
    public function all(): array
    {
        $dump = $this->mysqldump();
        $worker = $this->workerSeenAt();
        $scheduler = $this->schedulerSeenAt();
        $writable = $this->writable();

        return [
            'mysqldump' => [
                'ok' => $dump !== null,
                'label' => 'Database dump tool',
                'detail' => $dump !== null
                    ? $dump.' is available.'
                    : 'Not found on this server. Install mysql-client (or mariadb-client) '
                        .'and set BACKUP_MYSQLDUMP if the binary has another name.',
            ],
            'worker' => [
                'ok' => $this->heartbeatVerdict($worker),
                'label' => 'Queue worker',
                'detail' => $this->heartbeatDetail(
                    $worker,
                    'Backups run on the queue. Without a worker a backup stays in the queue '
                        .'and never starts: run `php artisan queue:work` under a supervisor.',
                ),
            ],
            'scheduler' => [
                'ok' => $this->heartbeatVerdict($scheduler),
                'label' => 'Scheduler',
                'detail' => $this->heartbeatDetail(
                    $scheduler,
                    'Automatic backups and the retention sweep both need the scheduler. Add '
                        .'`* * * * * php artisan schedule:run` to cron. Backup now still works without it.',
                ),
            ],
            'storage' => [
                'ok' => $writable,
                'label' => 'Storage is writable',
                'detail' => $writable
                    ? 'The archive folder can be written to.'
                    : 'The archive folder cannot be written to. Give the worker\'s user ownership '
                        .'of storage/ (e.g. sudo chown -R www-data:www-data storage).',
            ],
        ];
    }

    /** Whether anything a backup needs is known to be missing. */
    public function healthy(): bool
    {
        foreach ($this->all() as $check) {
            if ($check['ok'] === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * The dump binary, if it is there.
     *
     * Configurable rather than hard-coded because MariaDB 11 ships
     * `mariadb-dump` and no `mysqldump` at all — assuming the name would make
     * the whole module unusable on a large share of the servers it will meet.
     */
    public function mysqldump(): ?string
    {
        $binary = (string) config('backups.mysqldump', 'mysqldump');

        if ($binary === '') {
            return null;
        }

        /*
         * PATH is walked here rather than shelled out to.
         *
         * `which` is not installed everywhere and `command -v` needs a shell,
         * and both put a configured string on a command line for no gain — this
         * answers the same question with no subprocess, which also means it
         * costs nothing on a page that asks it on every render, and that a test
         * does not have to fake a process to describe a server without a dump
         * tool.
         */
        if (str_contains($binary, '/')) {
            // An absolute or relative path was configured: take it at its word.
            return is_file($binary) && is_executable($binary) ? $binary : null;
        }

        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ($directory === '') {
                continue;
            }

            $candidate = rtrim($directory, '/').'/'.$binary;

            if (is_file($candidate) && is_executable($candidate)) {
                return $binary;
            }
        }

        return null;
    }

    public function workerSeenAt(): ?Carbon
    {
        return $this->heartbeat(self::WORKER_HEARTBEAT);
    }

    public function schedulerSeenAt(): ?Carbon
    {
        return $this->heartbeat(self::SCHEDULER_HEARTBEAT);
    }

    /**
     * Whether an archive could be written right now.
     *
     * Asked of the disk rather than of `is_writable()`, so the answer is about
     * the disk the archives actually go to — and so a faked disk answers true in
     * a test rather than reporting the developer's own permissions.
     */
    public function writable(): bool
    {
        try {
            $disk = $this->archive->disk();

            return $disk->makeDirectory('.writable-check')
                && $disk->deleteDirectory('.writable-check');
        } catch (Throwable) {
            return false;
        }
    }

    private function heartbeat(string $key): ?Carbon
    {
        $seen = Cache::get($key);

        return is_numeric($seen) ? Carbon::createFromTimestamp((int) $seen) : null;
    }

    /**
     * true when it reported in recently, false when it reported in a while ago,
     * **null when it has never reported at all** — which is the ordinary state
     * of a cache that does not persist, not evidence of anything.
     */
    private function heartbeatVerdict(?Carbon $seen): ?bool
    {
        if ($seen === null) {
            return null;
        }

        return $seen->greaterThan(now()->subSeconds(self::HEARTBEAT_GRACE_SECONDS));
    }

    private function heartbeatDetail(?Carbon $seen, string $advice): string
    {
        if ($seen === null) {
            return 'Nothing has reported in yet, so this cannot be confirmed from here. '.$advice;
        }

        return $this->heartbeatVerdict($seen)
            ? 'Last seen '.$seen->diffForHumans().'.'
            : 'Last seen '.$seen->diffForHumans().'. '.$advice;
    }
}
