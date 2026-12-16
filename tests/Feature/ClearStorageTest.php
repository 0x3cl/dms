<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Services\Files\FolderService;
use App\Services\ProfileImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * What `storage:clear` will and will not empty.
 *
 * `db:wipe` drops tables and leaves the store untouched, which is correct and
 * is also how an installation ends up with a full disk referenced by nothing.
 * `files:purge --disk` deliberately refuses that state — an empty reference set
 * is an unmigrated database far more often than an empty store — so the two
 * commands divide the work by which state they are for, and the thing worth
 * holding in a test is that each refuses the other's.
 */
class ClearStorageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(FileStorage::DISK);
        Storage::fake('public');
        Storage::fake('local');
    }

    public function test_it_refuses_while_a_row_still_points_at_storage(): void
    {
        $file = $this->storedFile();

        $this->artisan('storage:clear', ['--apply' => true, '--force' => true])
            ->expectsOutputToContain('Refusing')
            ->assertExitCode(1);

        Storage::disk(FileStorage::DISK)->assertExists($file->storage_path);
    }

    public function test_it_empties_the_three_stores_once_the_rows_are_gone(): void
    {
        $file = $this->storedFile();
        $photo = app(ProfileImageService::class)->store(
            User::factory()->create(),
            UploadedFile::fake()->image('face.png'),
        );

        Storage::disk('local')->put('avatars/seed.svg', '<svg/>');

        // What `db:wipe` leaves: the bytes with nothing naming them. Forced,
        // because the point is a store whose rows are simply not there.
        File::query()->forceDelete();

        $this->artisan('storage:clear', ['--apply' => true, '--force' => true])
            ->assertExitCode(0);

        Storage::disk(FileStorage::DISK)->assertMissing($file->storage_path);
        Storage::disk('public')->assertMissing($photo);
        Storage::disk('local')->assertMissing('avatars/seed.svg');
    }

    public function test_a_dry_run_removes_nothing(): void
    {
        $file = $this->storedFile();
        $path = $file->storage_path;

        File::query()->forceDelete();

        $this->artisan('storage:clear')
            ->expectsOutputToContain('Would remove')
            ->assertExitCode(0);

        Storage::disk(FileStorage::DISK)->assertExists($path);
    }

    public function test_the_face_cache_is_kept_when_asked(): void
    {
        Storage::disk('local')->put('avatars/seed.svg', '<svg/>');

        $this->artisan('storage:clear', [
            '--apply' => true,
            '--keep-avatars' => true,
            '--force' => true,
        ])->assertExitCode(0);

        Storage::disk('local')->assertExists('avatars/seed.svg');
    }

    public function test_it_never_reaches_the_backup_archives(): void
    {
        Storage::fake('backups');
        Storage::disk('backups')->put('database-2026-12-16.sql.gz', 'dump');

        $this->artisan('storage:clear', ['--apply' => true, '--force' => true])
            ->assertExitCode(0);

        Storage::disk('backups')->assertExists('database-2026-12-16.sql.gz');
    }

    /** A real stored row, because there is no `FileFactory` and the path has to be the one the factory derives. */
    private function storedFile(): File
    {
        $owner = User::factory()->create();

        return app(FileStorage::class)->store(
            UploadedFile::fake()->create('notes.pdf', 8, 'application/pdf'),
            app(FolderService::class)->rootFor($owner),
            $owner,
        );
    }
}
