<?php

namespace Tests\Feature;

use App\Enums\ActivityAction;
use App\Models\ActivityLog;
use App\Models\BackupRun;
use App\Models\User;
use App\Services\Backups\BackupArchive;
use App\Services\Files\DeletionConfirmation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Erasing an archive, which is the one act in this module with no undo.
 *
 * It therefore asserts a code this server issued, exactly as withdrawing a
 * document does, and for the reason that rule was written: four digits is not a
 * secret — anyone who can replay the request can guess them — so what it
 * defends against is the muscle memory that confirms a dialog without reading
 * it. The archive being erased may be the last copy of the database somebody is
 * relying on, and nobody who is relying on it is in the room.
 *
 * `$purpose` is what binds a code to the act it was minted for. A code taken
 * for a document withdrawal must not satisfy this, which is the third test
 * here, and a code that has been spent must not satisfy it twice, which is the
 * fourth.
 *
 * Two things this deliberately does **not** do, both asserted: it does not
 * reach into the connected Google account, because a mirror that empties when
 * somebody tidies the server is not a mirror; and it does not remove the
 * `backup_runs` row, because the listing is read from the disk, so "a backup
 * was taken at 02:00 on the 4th and it was 61 MB" goes on being answerable
 * after the file is gone.
 */
class BackupDeletionTest extends TestCase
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
        $role = Role::findOrCreate('Backup Deleter', 'web');
        $role->givePermissionTo([
            Permission::findOrCreate('backups.read', 'web'),
            Permission::findOrCreate('backups.delete', 'web'),
        ]);

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /**
     * @return array<string, string>
     */
    private function payload(array $extra = []): array
    {
        return [
            'type' => 'manual',
            'date' => '2026-12-01',
            'filename' => '2026-12-01_020000_manual.sql.gz',
            ...$extra,
        ];
    }

    /** A code minted for this purpose, from the endpoint the dialog itself uses. */
    private function code(): string
    {
        return $this->post('/backups/confirm-code', ['purpose' => DeletionConfirmation::PURPOSE_BACKUP])
            ->json('code');
    }

    // --------------------------------------------------------------- refusals

    /** No code at all. */
    public function test_deleting_without_a_code_is_refused(): void
    {
        $this->actingAs($this->administrator())
            ->from('/backups')
            ->post('/backups/delete', $this->payload())
            ->assertSessionHasErrors();

        $this->assertTrue(Storage::disk(BackupArchive::DISK)->exists(self::PATH));
    }

    /** The wrong digits. */
    public function test_a_wrong_code_is_refused(): void
    {
        $this->actingAs($this->administrator());
        $code = $this->code();

        $this->from('/backups')
            ->post('/backups/delete', $this->payload([
                'confirmation' => $code === '0000' ? '1111' : '0000',
            ]))
            ->assertSessionHasErrors();

        $this->assertTrue(Storage::disk(BackupArchive::DISK)->exists(self::PATH));
    }

    /**
     * **A code minted for a document withdrawal does not satisfy this.** This is
     * what `$purpose` is for: a confirmation taken for a reversible act must
     * never be spendable on the one act nothing can undo.
     */
    public function test_a_code_minted_for_another_act_is_refused(): void
    {
        $administrator = $this->administrator();
        $administrator->givePermissionTo(Permission::findOrCreate('files.delete', 'web'));

        $this->actingAs($administrator);
        $withdrawal = $this->post('/files/confirm-code', ['purpose' => 'withdraw'])->json('code');

        $this->from('/backups')
            ->post('/backups/delete', $this->payload(['confirmation' => $withdrawal]))
            ->assertSessionHasErrors();

        $this->assertTrue(Storage::disk(BackupArchive::DISK)->exists(self::PATH));
    }

    /** And a code is spent on use, so it cannot delete a second archive. */
    public function test_a_spent_code_cannot_be_used_again(): void
    {
        $second = 'manual/2026-12-01/2026-12-01_020000_manual_files.zip';
        Storage::disk(BackupArchive::DISK)->put($second, 'zip');

        $this->actingAs($this->administrator());
        $code = $this->code();

        $this->post('/backups/delete', $this->payload(['confirmation' => $code]))
            ->assertSessionHas('success');

        $this->from('/backups')
            ->post('/backups/delete', $this->payload([
                'filename' => '2026-12-01_020000_manual_files.zip',
                'confirmation' => $code,
            ]))
            ->assertSessionHasErrors();

        $this->assertTrue(Storage::disk(BackupArchive::DISK)->exists($second));
    }

    /** A name this module did not generate is not deleted, code or no code. */
    public function test_a_name_this_module_did_not_generate_is_not_deleted(): void
    {
        Storage::disk(BackupArchive::DISK)->put('manual/2026-12-01/notes.txt', 'notes');

        $this->actingAs($this->administrator());

        $this->post('/backups/delete', $this->payload([
            'filename' => 'notes.txt',
            'confirmation' => $this->code(),
        ]))->assertSessionHas('error');

        $this->assertTrue(Storage::disk(BackupArchive::DISK)->exists('manual/2026-12-01/notes.txt'));
    }

    // ---------------------------------------------------------- the delete

    /** With a live code for this purpose, the archive goes. */
    public function test_a_live_code_deletes_the_archive(): void
    {
        $this->actingAs($this->administrator());

        $this->post('/backups/delete', $this->payload(['confirmation' => $this->code()]))
            ->assertSessionHas('success');

        $this->assertFalse(Storage::disk(BackupArchive::DISK)->exists(self::PATH));
    }

    /** And the activity trail keeps what was erased and how big it was. */
    public function test_the_delete_is_recorded_with_the_filename_and_the_size(): void
    {
        $this->actingAs($this->administrator());

        $this->post('/backups/delete', $this->payload(['confirmation' => $this->code()]));

        $row = ActivityLog::query()->where('action', ActivityAction::BackupDeleted->value)->sole();

        $this->assertSame('2026-12-01_020000_manual.sql.gz', $row->context['filename']);
        $this->assertSame('database', $row->context['target']);
        $this->assertSame(4, $row->context['size']);
    }

    /**
     * The run row survives, so the history of what was taken when stays
     * answerable after the bytes are gone.
     */
    public function test_the_run_row_survives_the_delete(): void
    {
        $run = BackupRun::query()->create([
            'type' => 'manual',
            'target' => 'database',
            'status' => 'completed',
            'path' => self::PATH,
            'size' => 4,
            'completed_at' => now(),
        ]);

        $this->actingAs($this->administrator());
        $this->post('/backups/delete', $this->payload(['confirmation' => $this->code()]));

        $this->assertDatabaseHas('backup_runs', ['id' => $run->id, 'path' => self::PATH]);
        $this->assertSame('completed', $run->refresh()->status);
    }

    /**
     * And the off-site copy is left alone. Nothing here touches Drive, which is
     * asserted as the *absence* of any change to the run's `drive_*` block —
     * the one place a copy's state is recorded.
     */
    public function test_the_off_site_copy_is_not_touched(): void
    {
        $run = BackupRun::query()->create([
            'type' => 'manual',
            'target' => 'database',
            'status' => 'completed',
            'path' => self::PATH,
            'drive_status' => 'copied',
            'drive_file_id' => '1aBcDeFgHiJkLmNoP',
            'drive_completed_at' => now(),
        ]);

        $this->actingAs($this->administrator());
        $this->post('/backups/delete', $this->payload(['confirmation' => $this->code()]));

        $run->refresh();

        $this->assertSame('copied', $run->drive_status);
        $this->assertSame('1aBcDeFgHiJkLmNoP', $run->drive_file_id);
        $this->assertNotNull($run->drive_completed_at);
    }

    /** An empty date folder is swept up, so the listing does not grow husks. */
    public function test_the_date_folder_goes_with_its_last_archive(): void
    {
        $this->actingAs($this->administrator());

        $this->post('/backups/delete', $this->payload(['confirmation' => $this->code()]));

        $this->assertSame([], app(BackupArchive::class)->list());
        $this->assertFalse(
            in_array('manual/2026-12-01', Storage::disk(BackupArchive::DISK)->allDirectories(), true),
        );
    }
}
