<?php

namespace App\Console\Commands;

use App\Enums\ActivityAction;
use App\Models\ActivityLog;
use App\Models\BackupSetting;
use App\Services\Backups\BackupArchive;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Remove archives older than the retention window.
 *
 * ## Two guards, and the first is the one that matters
 *
 * **The newest archive of each target is never pruned, whatever its age.** A
 * retention window must not be able to leave an installation with no backup at
 * all — and an office that stops taking backups for two months is precisely the
 * office whose last one it must not delete. The window is "how much history do
 * we keep", not "delete everything older than this".
 *
 * **A window of zero means retention is off**, and the command says so and
 * stops. Reading 0 as "keep nothing" would make an unconfigured number the most
 * destructive setting on the screen, which is the inverse of how every default
 * in this application is chosen — the same reasoning that gives
 * `files:purge --disk` its refusal when the reference set comes back empty.
 *
 * ## It never touches the off-site copy
 *
 * A mirror whose entries disappear when somebody tidies the server is not a
 * mirror. The retention window is this server's housekeeping, and the Google
 * account keeps whatever it was given until somebody removes it there.
 *
 * `--dry-run` rather than `--apply`, matching `files:purge`: this is a command
 * that defaults to *doing*, because the scheduler runs it nightly and a sweep
 * that defaults to reporting would silently never prune anything.
 */
class PruneBackups extends Command
{
    protected $signature = 'backups:prune
        {--days= : Keep archives this many days; defaults to the saved retention window}
        {--dry-run : Report what would be removed without removing it}';

    protected $description = 'Remove backup archives older than the retention window';

    public function handle(BackupArchive $archive): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $days = $this->days();

        if ($days === null) {
            $this->components->info('Retention is off, so nothing is pruned by age. Set a window on the Backups page, or pass --days.');

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->warn('Dry run. Nothing will be removed.');
            $this->newLine();
        }

        $cutoff = now()->subDays($days)->startOfDay();
        $archives = $archive->list();

        /*
         * The newest of each target, by the same ordering the listing uses — so
         * "newest" here means the same thing it means on the page.
         */
        $keep = [];

        foreach ($archives as $item) {
            $keep[$item['target']] ??= $item['filename'];
        }

        $removed = 0;
        $keptBytes = 0;
        $removedBytes = 0;

        foreach ($archives as $item) {
            /*
             * The date in the archive's own name, which is immutable, and never
             * the mtime: an mtime moves when a file is copied, synced or
             * restored from a backup of a backup, so ageing by it means a
             * `cp -r` of the backup folder silently resets the whole retention
             * window. A name this cannot parse is left alone rather than
             * treated as ancient — the safe answer for a command that unlinks.
             */
            $takenAt = $item['taken_at'] === null ? null : Carbon::parse($item['taken_at']);

            if ($takenAt === null || $takenAt->greaterThanOrEqualTo($cutoff)) {
                continue;
            }

            if (($keep[$item['target']] ?? null) === $item['filename']) {
                $this->line(sprintf(
                    '  <comment>kept</comment>   %s — the only %s backup left, so it stays whatever its age',
                    $item['filename'],
                    $item['target'],
                ));
                $keptBytes += $item['size'];

                continue;
            }

            $path = "{$item['type']}/{$item['date']}/{$item['filename']}";

            if (! $dryRun) {
                $archive->delete($path);

                /*
                 * A null actor, so the trail reads 'System' — the
                 * `files:purge` precedent. Nobody pressed anything; the
                 * retention window did this.
                 */
                ActivityLog::record(null, ActivityAction::BackupDeleted, null, [
                    'filename' => $item['filename'],
                    'target' => $item['target'],
                    'type' => $item['type'],
                    'size' => $item['size'],
                    'reason' => "older than {$days} days",
                ]);
            }

            $this->line(sprintf('  <info>%s</info> %s', $dryRun ? 'would remove' : 'removed     ', $item['filename']));
            $removed++;
            $removedBytes += $item['size'];
        }

        $this->newLine();
        $this->components->info(sprintf(
            '%s %d archive%s (%s), keeping anything newer than %s.',
            $dryRun ? 'Would remove' : 'Removed',
            $removed,
            $removed === 1 ? '' : 's',
            $this->bytes($removedBytes),
            $cutoff->toDateString(),
        ));

        if ($keptBytes > 0) {
            $this->line('A last backup of each target was kept regardless of age.');
        }

        return self::SUCCESS;
    }

    /** The window: the flag, else the saved setting, else null for "off". */
    private function days(): ?int
    {
        $option = $this->option('days');

        if ($option !== null && $option !== '') {
            $days = (int) $option;

            return $days > 0 ? $days : null;
        }

        $setting = BackupSetting::current();

        return $setting->prunesByAge() ? (int) $setting->keep_for_days : null;
    }

    private function bytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = $bytes > 0 ? (int) floor(log($bytes, 1024)) : 0;
        $power = min($power, count($units) - 1);

        return round($bytes / (1024 ** $power), 1).' '.$units[$power];
    }
}
