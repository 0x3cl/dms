<?php

namespace App\Services\Backups;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * The database half of a backup: `mysqldump`, gzipped as it streams.
 *
 * ## Why a subprocess and not PHP
 *
 * The obvious alternative is to walk the schema in PHP and build the SQL
 * ourselves, and it is wrong for a register: `mysqldump` is the tool whose
 * output `mysql` is guaranteed to read back, it knows about routines, triggers,
 * generated columns, character sets and every future thing we have not thought
 * of, and a restore that *almost* works is worse than no backup at all. The cost
 * is an operational prerequisite — a binary on the worker's PATH — which is why
 * {@see BackupPrerequisites} exists and why this asks it before it starts.
 *
 * ## Streamed, never buffered
 *
 * The dump is written into gzip as each chunk arrives, so peak memory is one
 * chunk rather than the whole database. A `->run()` that collected the output
 * first would hold the entire dump in PHP's memory, which on a real store is
 * how this fails on the day it is needed.
 *
 * ## The password goes in the environment
 *
 * `MYSQL_PWD` rather than `--password=`, because an argument is visible in `ps`
 * to every user on the box for as long as the dump runs. Never interpolated into
 * a shell string either: the command is an array, so there is no shell and
 * nothing to quote.
 */
class DatabaseBackupService implements BackupCreator
{
    public function __construct(
        private readonly BackupArchive $archive,
        private readonly BackupPrerequisites $prerequisites,
    ) {}

    /**
     * Dump the database and store it as `{type}/{Y-m-d}/{Y-m-d_His}_{type}.sql.gz`.
     *
     * @param  (callable(int): void)|null  $onProgress
     */
    public function create(string $type, ?callable $onProgress = null): string
    {
        /*
         * Asked first, and answered with a sentence somebody can act on. Letting
         * Process fail instead puts "sh: 1: mysqldump: not found" on a run's row,
         * which tells an administrator that the application is broken rather
         * than that one package is missing.
         */
        $binary = $this->prerequisites->mysqldump();

        if ($binary === null) {
            throw new RuntimeException(
                'No database dump tool was found on this server. Install mysql-client '
                .'(or mariadb-client) and set BACKUP_MYSQLDUMP if the binary has another name.'
            );
        }

        $path = $this->archive->pathFor($type, 'database');
        $disk = $this->archive->disk();
        $absolute = $this->archive->prepare($path);

        $connection = config('database.connections.'.config('database.default'));
        $estimatedBytes = $this->estimatedSize((string) ($connection['database'] ?? ''));

        $gzip = @gzopen($absolute, 'wb6');

        if ($gzip === false) {
            throw new RuntimeException(BackupArchive::unwritableMessage($path));
        }

        $dumpedBytes = 0;
        $reportedProgress = -1;

        $result = Process::env(['MYSQL_PWD' => (string) ($connection['password'] ?? '')])
            ->timeout((int) config('backups.dump_timeout', 600))
            ->start([
                $binary,
                '--host='.($connection['host'] ?? '127.0.0.1'),
                '--port='.($connection['port'] ?? 3306),
                '--user='.($connection['username'] ?? ''),
                // The register's own consistency: one transaction, so the dump is
                // the database as it stood at one moment rather than a smear
                // across however long it took.
                '--single-transaction',
                '--routines',
                '--triggers',
                // Without this the dump needs the PROCESS privilege, which an
                // application's own database user usually does not have.
                '--no-tablespaces',
                (string) ($connection['database'] ?? ''),
            ], function (string $stream, string $output) use ($gzip, $estimatedBytes, $onProgress, &$dumpedBytes, &$reportedProgress): void {
                if ($stream !== 'out') {
                    return;
                }

                gzwrite($gzip, $output);
                $dumpedBytes += strlen($output);

                /*
                 * An estimate, and honestly one: it compares uncompressed bytes
                 * written against the schema's reported data length, which
                 * ignores indexes and is stale between table statistics runs.
                 * Capped at 99 so the bar never claims to be finished while the
                 * process is still running — the one thing a progress bar must
                 * not do.
                 */
                $progress = $estimatedBytes > 0
                    ? min(99, intdiv($dumpedBytes * 100, $estimatedBytes))
                    : 0;

                if ($onProgress !== null && $progress !== $reportedProgress) {
                    $reportedProgress = $progress;
                    $onProgress($progress);
                }
            })
            ->wait();

        gzclose($gzip);

        if ($result->failed()) {
            // The contract: a failure leaves nothing behind. A truncated dump on
            // disk is indistinguishable from a backup until a restore needs it.
            $disk->delete($path);

            throw new RuntimeException('Database backup failed: '.trim($result->errorOutput()));
        }

        return $path;
    }

    /**
     * Roughly how many bytes the dump will produce, for the progress estimate
     * only. Nothing depends on it being right.
     */
    private function estimatedSize(string $database): int
    {
        if ($database === '') {
            return 0;
        }

        try {
            return (int) DB::table('information_schema.tables')
                ->where('table_schema', $database)
                ->sum(DB::raw('data_length'));
        } catch (\Throwable) {
            /*
             * A database user without access to information_schema is a
             * perfectly good backup user. Losing the estimate means the bar sits
             * at 0% until the dump finishes, which is worse than a bar and much
             * better than a refused backup.
             */
            return 0;
        }
    }
}
