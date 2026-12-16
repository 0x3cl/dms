<?php

namespace App\Console\Commands;

use App\Services\Setup\SetupInspector;
use Illuminate\Console\Command;

/**
 * Say whether this installation is ready, from a shell.
 *
 * The Setup screen asks the same questions of the same inspector, and a page is
 * the wrong surface for a provisioning run: this exits non-zero when something
 * *required* is missing, so a deploy can fail on the answer rather than the
 * office discovering it the first time somebody uploads a document and the file
 * 404s. `backups:doctor` is the precedent and stays — it answers the narrower
 * question, and a deploy that only takes backups should not have to read this
 * whole list.
 *
 * Optional checks are reported and never fail the run: an install with no
 * Reverb and no Drive account is a working install.
 *
 * It takes no `--dry-run` and no `--apply`, because it changes nothing.
 */
class SetupDoctor extends Command
{
    protected $signature = 'setup:doctor {--all : Report optional checks as well}';

    protected $description = 'Check that this installation is set up correctly';

    public function handle(SetupInspector $inspector): int
    {
        $failed = 0;

        foreach ($inspector->groups() as $group) {
            $checks = $this->option('all')
                ? $group['checks']
                : array_values(array_filter(
                    $group['checks'],
                    // An optional check that has *failed* is still worth saying:
                    // what is suppressed is the noise of one nobody asked for.
                    fn (array $check): bool => $check['required'] || $check['ok'] === false,
                ));

            if ($checks === []) {
                continue;
            }

            $this->newLine();
            $this->line('  <options=bold>'.$group['label'].'</>');
            $this->newLine();

            foreach ($checks as $check) {
                /*
                 * Three states, as the backups strip has: `null` is "cannot be
                 * told from here", which is the ordinary answer for a heartbeat
                 * on a fresh install and must not read as a fault.
                 */
                [$symbol, $tone] = match ($check['ok']) {
                    true => ['✔', 'info'],
                    false => ['✘', $check['required'] ? 'error' : 'comment'],
                    default => ['?', 'comment'],
                };

                $suffix = $check['required'] ? '' : ' <comment>(optional)</comment>';

                $this->line(sprintf('    <%s>%s</%s>  %s%s', $tone, $symbol, $tone, $check['label'], $suffix));
                $this->line('       '.$check['detail']);

                if ($check['required'] && $check['ok'] === false) {
                    $failed++;
                }
            }
        }

        $this->newLine();

        if ($failed > 0) {
            $this->components->error(sprintf(
                '%d required check%s failed. Fix these before running the application.',
                $failed,
                $failed === 1 ? '' : 's',
            ));

            return self::FAILURE;
        }

        $this->components->info('Everything this application requires is in place.');

        return self::SUCCESS;
    }
}
