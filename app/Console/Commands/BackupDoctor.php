<?php

namespace App\Console\Commands;

use App\Services\Backups\BackupPrerequisites;
use Illuminate\Console\Command;

/**
 * Say whether this installation can actually take a backup.
 *
 * Four things have to be true and not one of them is a database row: a dump
 * binary on the PATH, a queue worker, the scheduler, and a writable archive
 * folder. The Backups page reports the same four in a strip, but a page is the
 * wrong surface for a deploy script — this exits non-zero when something
 * required is missing, so a provisioning run can fail on it rather than
 * discovering the gap at two in the morning when the first scheduled backup
 * does not happen.
 *
 * It takes no `--dry-run` and no `--apply`, because it changes nothing.
 */
class BackupDoctor extends Command
{
    protected $signature = 'backups:doctor';

    protected $description = 'Check that this installation can take backups';

    public function handle(BackupPrerequisites $prerequisites): int
    {
        $checks = $prerequisites->all();
        $failed = 0;

        $this->newLine();

        foreach ($checks as $check) {
            /*
             * Three states, not two. `null` is "cannot tell from here" — the
             * worker and the scheduler report themselves through the cache, and
             * an install running the array driver keeps nothing between
             * requests. Painting that as a failure would make a healthy server
             * look broken, and a check that cries wolf is one nobody reads.
             */
            [$symbol, $tone] = match ($check['ok']) {
                true => ['✔', 'info'],
                false => ['✘', 'error'],
                default => ['?', 'comment'],
            };

            $this->line(sprintf('  <%s>%s</%s>  %s', $tone, $symbol, $tone, $check['label']));
            $this->line('     '.$check['detail']);
            $this->newLine();

            if ($check['ok'] === false) {
                $failed++;
            }
        }

        if ($failed > 0) {
            $this->components->error(sprintf(
                '%d of %d checks failed. Backups will not work until they pass.',
                $failed,
                count($checks),
            ));

            return self::FAILURE;
        }

        $this->components->info('Everything a backup needs is in place.');

        return self::SUCCESS;
    }
}
