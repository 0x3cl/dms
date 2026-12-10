<?php

namespace Tests\Feature;

use App\Enums\ActivityAction;
use App\Enums\NotificationKind;
use App\Events\BackupRunProgressed;
use App\Jobs\CreateBackup;
use App\Models\BackupRun;
use App\Models\User;
use App\Notifications\BackupRunReported;
use App\Services\Backups\BackupArchive;
use App\Services\Backups\FileBackupService;
use App\Services\Files\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Producing an archive, and the four ways it can go wrong.
 *
 * The two creators are different enough to be tested apart — one streams a
 * subprocess into gzip, the other walks two disks into a zip — but they share
 * the contract that matters and it is asserted on both: a **failure leaves no
 * file behind**. A half-written dump that looks like a backup is worse than no
 * backup, because somebody will restore it.
 *
 * The last test here is the one that was written from a defect rather than from
 * the design. `ActivityLog::record()` dispatches a `ShouldBroadcastNow` event,
 * which throws with the websocket server down — so an audit write from inside
 * this job could strand a good archive's run at `processing`, or, caught in the
 * wrong place, report a successful backup as failed.
 */
class BackupCreationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(BackupArchive::DISK);
        Storage::fake(FileStorage::DISK);
        Storage::fake('public');
    }

    private function administrator(): User
    {
        $role = Role::findOrCreate('Backup Operator', 'web');
        $role->givePermissionTo(Permission::findOrCreate('backups.read', 'web'));

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function queued(string $target, ?User $requester = null): BackupRun
    {
        return BackupRun::query()->create([
            'user_id' => $requester?->id,
            'requested_by_name' => $requester?->name,
            'type' => 'manual',
            'target' => $target,
        ]);
    }

    // --------------------------------------------------------- the storage zip

    /**
     * The archive carries a manifest and both source trees under the prefixes a
     * restore puts them back at. The prefix is not decoration: the two archives
     * are only useful together, and somebody holding a zip six months from now
     * has nothing else to tell them which tree was which.
     */
    public function test_the_storage_archive_carries_a_manifest_and_both_trees(): void
    {
        Storage::disk(FileStorage::DISK)->put('2026/12/abc.pdf', 'bytes');
        Storage::disk('public')->put('ptri.png', 'logo');

        $path = app(FileBackupService::class)->create('manual');

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open(Storage::disk(BackupArchive::DISK)->path($path)) === true);

        $names = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $names[] = $zip->getNameIndex($index);
        }

        $zip->close();

        $this->assertContains('manifest.json', $names);
        $this->assertContains('documents/2026/12/abc.pdf', $names);
        $this->assertContains('public/ptri.png', $names);
    }

    /**
     * The manifest is the restore instructions, which is the whole reason this
     * module has no restore button: the procedure travels with the bytes rather
     * than living only in a document somebody has to still have.
     */
    public function test_the_manifest_names_where_each_tree_goes_back(): void
    {
        Storage::disk(FileStorage::DISK)->put('2026/12/abc.pdf', 'bytes');

        $path = app(FileBackupService::class)->create('manual');

        $zip = new \ZipArchive;
        $zip->open(Storage::disk(BackupArchive::DISK)->path($path));
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        $zip->close();

        $this->assertIsArray($manifest);
        $this->assertArrayHasKey('restore', $manifest);
        $this->assertArrayHasKey('files', $manifest);

        // Both trees are named, with where each goes back to.
        $this->assertStringContainsString(
            'storage/app/private/documents',
            implode("\n", $manifest['restore']),
        );
        $this->assertStringContainsString(
            'storage/app/public',
            implode("\n", $manifest['restore']),
        );

        // And it says out loud that it is half a backup.
        $this->assertStringContainsString('.sql.gz', implode("\n", $manifest['restore']));
    }

    /**
     * **The archive is never in its own listing**, and this asserts it as the
     * property rather than as a deny list.
     *
     * PROCMIS needs an `EXCLUDED` constant for this because its archives sit
     * inside a disk it also archives. The `backups` disk is rooted outside both
     * source roots, so the recursion is structurally impossible — the same shape
     * of argument `FilePathFactory` makes about traversal, and the reason there
     * is no list here to forget to update.
     */
    public function test_an_archive_is_never_inside_an_archive(): void
    {
        Storage::disk(FileStorage::DISK)->put('2026/12/abc.pdf', 'bytes');

        $first = app(FileBackupService::class)->create('manual');

        /*
         * A second later, deliberately: the archive name is the moment it was
         * taken to the second, so two in the same second are one file — which
         * is the right answer for a module whose runs are minutes apart, and
         * would make this test assert nothing at all.
         */
        $this->travel(1)->second();

        $second = app(FileBackupService::class)->create('manual');

        $zip = new \ZipArchive;
        $zip->open(Storage::disk(BackupArchive::DISK)->path($second));
        $names = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $names[] = $zip->getNameIndex($index);
        }

        $zip->close();

        foreach ($names as $name) {
            $this->assertStringNotContainsString('.sql.gz', $name);
            $this->assertStringNotContainsString('_files.zip', $name);
        }

        $this->assertNotSame($first, $second);
    }

    /** An empty store still produces a readable archive, not a refusal. */
    public function test_an_empty_store_still_produces_an_archive(): void
    {
        $path = app(FileBackupService::class)->create('auto');

        $this->assertTrue(Storage::disk(BackupArchive::DISK)->exists($path));
        $this->assertTrue(app(BackupArchive::class)->recognises($path));
    }

    // ------------------------------------------------------------ the dump

    /**
     * No dump program means a sentence naming the package to install, not
     * "sh: 1: mysqldump: not found" written onto somebody's backup row.
     */
    public function test_a_missing_dump_program_is_refused_with_an_actionable_message(): void
    {
        config()->set('backups.mysqldump', '/nonexistent/mysqldump');

        $run = $this->queued('database');

        (new CreateBackup($run))->handle(app(BackupArchive::class));

        $run->refresh();

        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('mysql-client', (string) $run->error);
        $this->assertNull($run->path);
    }

    /**
     * A dump that fails part-way leaves **nothing** on the disk. The gzip stream
     * is opened before the subprocess runs, so without the unlink there is a
     * file of the right name holding half a database.
     */
    public function test_a_failing_dump_leaves_no_file_behind(): void
    {
        Process::fake(['*' => Process::result(output: '', errorOutput: 'Access denied', exitCode: 1)]);

        $run = $this->queued('database');

        (new CreateBackup($run))->handle(app(BackupArchive::class));

        $this->assertSame('failed', $run->refresh()->status);
        $this->assertSame([], app(BackupArchive::class)->list());
    }

    /** And the failure is announced, to the person who asked and to the trail. */
    public function test_a_failure_is_recorded_and_notified(): void
    {
        Notification::fake();
        Process::fake(['*' => Process::result(output: '', errorOutput: 'Access denied', exitCode: 1)]);

        $administrator = $this->administrator();
        $run = $this->queued('database', $administrator);

        (new CreateBackup($run))->handle(app(BackupArchive::class));

        $this->assertDatabaseHas('activity_logs', ['action' => ActivityAction::BackupFailed->value]);

        Notification::assertSentTo(
            $administrator,
            BackupRunReported::class,
            fn (BackupRunReported $notification): bool => $notification->toArray($administrator)['kind']
                === NotificationKind::BackupFailed->value,
        );
    }

    // ----------------------------------------------------- the run's own row

    /** A completed run carries the path, the size read back off the disk, and 100%. */
    public function test_a_completed_run_records_the_path_and_the_size(): void
    {
        Notification::fake();
        Storage::disk(FileStorage::DISK)->put('2026/12/abc.pdf', 'bytes');

        $run = $this->queued('files');

        (new CreateBackup($run))->handle(app(BackupArchive::class));

        $run->refresh();

        $this->assertSame('completed', $run->status);
        $this->assertSame(100, $run->progress);
        $this->assertNotNull($run->path);
        $this->assertSame(Storage::disk(BackupArchive::DISK)->size($run->path), $run->size);
        $this->assertNotNull($run->completed_at);
    }

    /**
     * **A broken websocket must not break a backup.**
     *
     * The event is `ShouldBroadcastNow`, so it goes out synchronously inside the
     * job; with no Reverb server reachable it throws. Every announcement and
     * every audit write from inside this job is therefore wrapped — and this is
     * the test that says so, because the failure mode is a *successful* archive
     * reported as a failure, which is the one lie a backup module cannot tell.
     */
    public function test_a_throwing_broadcast_does_not_fail_the_run(): void
    {
        Notification::fake();
        Storage::disk(FileStorage::DISK)->put('2026/12/abc.pdf', 'bytes');

        Event::listen(BackupRunProgressed::class, function (): void {
            throw new RuntimeException('Reverb is not running');
        });

        $run = $this->queued('files');

        (new CreateBackup($run))->handle(app(BackupArchive::class));

        $run->refresh();

        $this->assertSame('completed', $run->status);
        $this->assertTrue(Storage::disk(BackupArchive::DISK)->exists($run->path));
    }

    /**
     * A run already settled is left alone. The queue can hand a job to a second
     * worker after a timeout, and the second must not overwrite a completed
     * run's row or send a second notification about one backup.
     */
    public function test_a_settled_run_is_not_touched_again(): void
    {
        Notification::fake();

        $run = $this->queued('files');
        $run->update(['status' => 'completed', 'path' => 'manual/2026-12-01/2026-12-01_020000_manual_files.zip']);

        (new CreateBackup($run))->handle(app(BackupArchive::class));

        $this->assertSame(
            'manual/2026-12-01/2026-12-01_020000_manual_files.zip',
            $run->refresh()->path,
        );

        Notification::assertNothingSent();
    }

    /**
     * Whatever kills the job, the run does not stay at `processing`. A run with
     * no end is the state the page cannot explain and nobody can clear.
     */
    public function test_a_killed_job_never_leaves_a_run_processing(): void
    {
        Notification::fake();

        $run = $this->queued('database');
        $run->update(['status' => 'processing', 'progress' => 40]);

        (new CreateBackup($run))->failed(new RuntimeException('worker was killed'));

        $this->assertSame('failed', $run->refresh()->status);
        $this->assertNotNull($run->refresh()->error);
    }
}
