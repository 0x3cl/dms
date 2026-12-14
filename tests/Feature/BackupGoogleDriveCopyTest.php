<?php

namespace Tests\Feature;

use App\Enums\NotificationKind;
use App\Jobs\CopyBackupToGoogleDrive;
use App\Models\BackupRun;
use App\Models\GoogleDriveSetting;
use App\Models\User;
use App\Notifications\BackupRunReported;
use App\Services\Backups\BackupArchive;
use App\Services\Backups\GoogleDriveBackupMirror;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The off-site copy, and the standing rule the copy job obeys.
 *
 * **Nothing in `CopyBackupToGoogleDrive` may write `status`, `path`, `size`,
 * `error` or `completed_at`.** A copy failing is not a backup failing: the
 * archive is on the server and downloadable throughout, and an administrator
 * reading "backup failed" will go and take another one for no reason. Every
 * test here that exercises a failure asserts the `backup_runs` row's own half
 * is untouched.
 *
 * The mirror itself is a double. The real one needs Google's API, an OAuth
 * round trip and a folder resolver, none of which a test can faithfully stand
 * in for — and none of which is what these tests are about. What they are about
 * is the job: that it asks `hasCopy()` before **every** upload, that a failure
 * reaches `failed()` rather than being swallowed, and that a stand-in run
 * adopted for an orphaned archive is dated from the archive's name.
 */
class BackupGoogleDriveCopyTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = 'manual/2026-12-01/2026-12-01_020000_manual.sql.gz';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(BackupArchive::DISK);
        Storage::disk(BackupArchive::DISK)->put(self::PATH, 'dump');
    }

    private function administrator(): User
    {
        $role = Role::findOrCreate('Backup Copier', 'web');
        $role->givePermissionTo([
            Permission::findOrCreate('backups.read', 'web'),
            Permission::findOrCreate('backups.create', 'web'),
        ]);

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /** A connected Google account, so `isConfigured()` answers true. */
    private function connectDrive(): void
    {
        GoogleDriveSetting::query()->create([
            'client_id' => 'client.apps.googleusercontent.com',
            'client_secret' => 'secret',
            'refresh_token' => 'token',
            'account_email' => 'records@ptri.dost.gov.ph',
            'connected_at' => now(),
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function completedRun(array $attributes = []): BackupRun
    {
        $run = BackupRun::query()->create([
            'type' => 'manual',
            'target' => 'database',
            'drive_status' => 'queued',
            ...$attributes,
        ]);

        $run->forceFill([
            'status' => 'completed',
            'progress' => 100,
            'path' => self::PATH,
            'size' => 4,
            'completed_at' => now(),
        ])->save();

        return $run->refresh();
    }

    /**
     * A mirror that reports whether it already holds a copy, counts its
     * uploads, and can be told to fail.
     */
    private function mirror(bool $hasCopy = false, ?string $failWith = null): object
    {
        $double = new class($hasCopy, $failWith) extends GoogleDriveBackupMirror
        {
            public int $uploads = 0;

            public int $checks = 0;

            public function __construct(private bool $copyPresent, private ?string $failWith)
            {
                // Deliberately not calling the parent: the collaborators it
                // takes are the Google plumbing this double exists to avoid.
            }

            public function hasCopy(string $path): bool
            {
                $this->checks++;

                return $this->copyPresent;
            }

            public function upload(string $path): string
            {
                $this->uploads++;

                if ($this->failWith !== null) {
                    throw new RuntimeException($this->failWith);
                }

                return 'drive-file-id';
            }
        };

        $this->app->instance(GoogleDriveBackupMirror::class, $double);

        return $double;
    }

    // ------------------------------------------------------------ the copy

    /** The ordinary case: one upload, the file id kept, the run told about it. */
    public function test_a_copy_records_the_file_id(): void
    {
        Notification::fake();
        $mirror = $this->mirror();
        $run = $this->completedRun();

        (new CopyBackupToGoogleDrive($run))->handle($mirror);

        $run->refresh();

        $this->assertSame('completed', $run->drive_status);
        $this->assertSame(100, $run->drive_progress);
        $this->assertSame('drive-file-id', $run->drive_file_id);
        $this->assertNotNull($run->drive_completed_at);
        $this->assertNull($run->drive_error);
        $this->assertSame(1, $mirror->uploads);
    }

    /**
     * **`hasCopy()` is asked before every upload**, so a retry after something
     * threw *past* the write does not send tens of megabytes again — which is
     * what left two files of one name in a Drive folder, something Drive
     * permits and nothing downstream complains about.
     */
    public function test_a_copy_drive_already_holds_is_not_sent_again(): void
    {
        Notification::fake();
        $mirror = $this->mirror(hasCopy: true);
        $run = $this->completedRun();

        (new CopyBackupToGoogleDrive($run))->handle($mirror);

        $this->assertSame(1, $mirror->checks);
        $this->assertSame(0, $mirror->uploads);
        $this->assertSame('completed', $run->refresh()->drive_status);
    }

    /** And the copy is announced to whoever asked for the backup. */
    public function test_a_finished_copy_is_notified(): void
    {
        Notification::fake();
        $administrator = $this->administrator();

        $mirror = $this->mirror();
        $run = $this->completedRun(['user_id' => $administrator->id, 'requested_by_name' => $administrator->name]);

        (new CopyBackupToGoogleDrive($run))->handle($mirror);

        Notification::assertSentTo(
            $administrator,
            BackupRunReported::class,
            fn (BackupRunReported $notification): bool => $notification->toArray($administrator)['kind']
                === NotificationKind::BackupCopied->value,
        );
    }

    // ---------------------------------------------------------- the failures

    /**
     * A failing upload is **not** caught in `handle()`. Letting it propagate is
     * what makes `$tries` and `$backoff` work — catching it would turn a
     * transient 503 from Google into a permanent failure on the first attempt.
     */
    public function test_a_failing_upload_propagates(): void
    {
        $mirror = $this->mirror(failWith: 'Google said no');
        $run = $this->completedRun();

        $this->expectException(RuntimeException::class);

        (new CopyBackupToGoogleDrive($run))->handle($mirror);
    }

    /**
     * **A failed copy moves only the `drive_*` block.** The backup itself stayed
     * completed and downloadable the whole time, and this is the assertion that
     * holds the standing rule in place.
     */
    public function test_a_failed_copy_leaves_the_backup_alone(): void
    {
        Notification::fake();
        $run = $this->completedRun();

        (new CopyBackupToGoogleDrive($run))->failed(new RuntimeException('Google said no'));

        $run->refresh();

        $this->assertSame('failed', $run->drive_status);
        $this->assertSame('Google said no', $run->drive_error);

        // And the backup's own half, untouched.
        $this->assertSame('completed', $run->status);
        $this->assertSame(self::PATH, $run->path);
        $this->assertSame(4, $run->size);
        $this->assertNull($run->error);
        $this->assertNotNull($run->completed_at);
        $this->assertTrue(Storage::disk(BackupArchive::DISK)->exists(self::PATH));
    }

    /** The message says the backup is safe, because it is. */
    public function test_a_failed_copy_says_the_backup_is_safe(): void
    {
        Notification::fake();
        $administrator = $this->administrator();
        $run = $this->completedRun(['user_id' => $administrator->id, 'requested_by_name' => $administrator->name]);

        (new CopyBackupToGoogleDrive($run))->failed(new RuntimeException('Google said no'));

        Notification::assertSentTo(
            $administrator,
            BackupRunReported::class,
            function (BackupRunReported $notification) use ($administrator): bool {
                $payload = $notification->toArray($administrator);

                return $payload['kind'] === NotificationKind::BackupCopyFailed->value
                    && str_contains($payload['message'], 'safe on the server');
            },
        );
    }

    /** A copy that finished is not then marked failed by a late `failed()`. */
    public function test_a_finished_copy_is_not_overwritten_by_a_late_failure(): void
    {
        Notification::fake();
        $run = $this->completedRun(['drive_status' => 'completed']);

        (new CopyBackupToGoogleDrive($run))->failed(new RuntimeException('too late'));

        $this->assertSame('completed', $run->refresh()->drive_status);
        $this->assertNull($run->drive_error);
    }

    /** An incomplete backup is never copied — there is nothing finished to send. */
    public function test_an_unfinished_run_is_not_copied(): void
    {
        Notification::fake();
        $mirror = $this->mirror();

        $run = BackupRun::query()->create([
            'type' => 'manual',
            'target' => 'database',
            'status' => 'processing',
            'drive_status' => 'queued',
        ]);

        (new CopyBackupToGoogleDrive($run))->handle($mirror);

        $this->assertSame(0, $mirror->uploads);
        $this->assertSame('queued', $run->refresh()->drive_status);
    }

    // --------------------------------------------------------- catching up

    /** With no account connected, there is nothing to sync to and it says so. */
    public function test_syncing_without_a_connected_account_is_refused(): void
    {
        Bus::fake();

        $this->actingAs($this->administrator())
            ->from('/backups')
            ->post('/backups/sync-to-drive', ['date' => '2026-12-01'])
            ->assertSessionHas('error');

        Bus::assertNothingDispatched();
    }

    /** A whole date folder is queued, one job per archive in it. */
    public function test_a_date_folder_is_queued_archive_by_archive(): void
    {
        Bus::fake();
        $this->connectDrive();

        Storage::disk(BackupArchive::DISK)->put('manual/2026-12-01/2026-12-01_020000_manual_files.zip', 'zip');

        $this->actingAs($this->administrator())
            ->post('/backups/sync-to-drive', ['date' => '2026-12-01'])
            ->assertSessionHas('success');

        Bus::assertDispatchedTimes(CopyBackupToGoogleDrive::class, 2);
    }

    /**
     * **An archive with no run gets a stand-in, dated from its own name.**
     *
     * The listing comes from the disk, so an archive taken before this module
     * recorded runs — or whose row was pruned — has nothing to carry the copy's
     * state. The stand-in's `created_at` is the archive's own moment, because
     * the notification's link is built from it and a row stamped today would
     * point at a folder the archive is not in.
     */
    public function test_an_archive_with_no_run_is_adopted_and_dated_from_its_name(): void
    {
        Bus::fake();
        $this->connectDrive();

        $this->travelTo('2027-03-15 10:00');

        $this->actingAs($this->administrator())
            ->post('/backups/sync-to-drive', ['date' => '2026-12-01'])
            ->assertSessionHas('success');

        $run = BackupRun::query()->sole();

        $this->assertSame(self::PATH, $run->path);
        $this->assertSame('completed', $run->status);
        $this->assertSame('queued', $run->drive_status);

        // The archive's own moment, not today's.
        $this->assertSame('2026-12-01 02:00:00', $run->created_at->toDateTimeString());
    }

    /** Adopting is idempotent: `path` is unique, so a second sync reuses the row. */
    public function test_syncing_twice_does_not_create_a_second_run(): void
    {
        Bus::fake();
        $this->connectDrive();

        $this->actingAs($this->administrator());

        $this->post('/backups/sync-to-drive', ['date' => '2026-12-01']);
        $this->post('/backups/sync-to-drive', ['date' => '2026-12-01']);

        $this->assertSame(1, BackupRun::query()->count());
    }

    /**
     * A copy already in flight keeps its state — resetting it to queued would
     * throw away the progress of an upload that is running — and the job is
     * dispatched anyway, because it is unique per run.
     */
    public function test_a_copy_in_flight_keeps_its_progress(): void
    {
        Bus::fake();
        $this->connectDrive();

        $run = $this->completedRun(['drive_status' => 'uploading']);
        $run->update(['drive_progress' => 60]);

        $this->actingAs($this->administrator())
            ->post('/backups/sync-to-drive', ['date' => '2026-12-01', 'filename' => basename(self::PATH)])
            ->assertSessionHas('success');

        $run->refresh();

        $this->assertSame('uploading', $run->drive_status);
        $this->assertSame(60, $run->drive_progress);

        Bus::assertDispatched(CopyBackupToGoogleDrive::class);
    }

    /** An archive that is gone is not queued for a copy. */
    public function test_a_missing_archive_is_not_queued(): void
    {
        Bus::fake();
        $this->connectDrive();

        $this->actingAs($this->administrator())
            ->from('/backups')
            ->post('/backups/sync-to-drive', ['date' => '2020-01-01'])
            ->assertSessionHas('error');

        Bus::assertNothingDispatched();
    }
}
