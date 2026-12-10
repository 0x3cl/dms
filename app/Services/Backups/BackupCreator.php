<?php

namespace App\Services\Backups;

use App\Jobs\CreateBackup;

/**
 * One target's archive writer.
 *
 * Two implementations, {@see DatabaseBackupService} and
 * {@see FileBackupService}, and the interface exists so that
 * {@see CreateBackup} is one job rather than two: everything around
 * the work — the row, the status, the progress, the notification, the audit row,
 * the off-site copy — is identical, and only the bytes differ.
 */
interface BackupCreator
{
    /**
     * Create one archive of this creator's target and return its path on the
     * backups disk, relative to the disk root.
     *
     * While it runs, `$onProgress` receives a 0–99 percentage. It never
     * receives 100: the run reaches 100 when the row is written, not when the
     * bytes stop, because an archive is not finished until its size has been
     * read and recorded.
     *
     * A failure throws, and leaves **no** partial archive behind. That is part
     * of the contract rather than an implementation detail: a half-written dump
     * on disk is indistinguishable from a backup until somebody tries to
     * restore from it.
     *
     * @param  (callable(int): void)|null  $onProgress
     *
     * @throws \RuntimeException
     */
    public function create(string $type, ?callable $onProgress = null): string;
}
