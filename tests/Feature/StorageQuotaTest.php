<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\Folder;
use App\Models\Section;
use App\Models\UploadSetting;
use App\Models\User;
use App\Services\Files\FileManager;
use App\Services\Files\FileStorage;
use App\Services\Files\FolderService;
use App\Services\Files\StorageQuota;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * What one account may occupy.
 *
 * The tests are organised around the three decisions the service makes rather
 * than around its methods: what counts as used (everything on the disk, trash
 * and superseded versions included), what zero means (no ceiling, in both
 * places it can be written), and which writes are bounded (every one that puts
 * new bytes on the disk, through the one seam they all pass).
 */
class StorageQuotaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        Storage::fake('public');
    }

    private function quota(): StorageQuota
    {
        return app(StorageQuota::class);
    }

    private function staff(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Roles::STAFF);

        return $user;
    }

    private function root(User $user): Folder
    {
        return app(FolderService::class)->rootFor($user);
    }

    /** @param  int  $kilobytes  the fake file's size */
    private function fileIn(Folder $folder, User $owner, string $name = 'notes.pdf', int $kilobytes = 8): File
    {
        return app(FileStorage::class)->store(
            UploadedFile::fake()->create($name, $kilobytes, 'application/pdf'),
            $folder,
            $owner,
        );
    }

    private function setDefaultQuota(int $megabytes): void
    {
        UploadSetting::query()->sole()->update(['default_quota_bytes' => $megabytes * 1024 * 1024]);
    }

    // ---- What the ceiling is ----------------------------------------------

    /** Nothing is bounded until somebody sets a number. */
    public function test_there_is_no_ceiling_by_default(): void
    {
        $user = $this->staff();

        $this->assertSame(0, $this->quota()->limitFor($user));
        $this->assertNull($this->quota()->remainingFor($user));
        $this->assertNull($this->quota()->summaryFor($user)['limit']);
    }

    public function test_the_office_default_applies_to_an_account_with_no_override(): void
    {
        $this->setDefaultQuota(50);

        $this->assertSame(50 * 1024 * 1024, $this->quota()->limitFor($this->staff()));
    }

    public function test_an_account_override_wins_over_the_office_default(): void
    {
        $this->setDefaultQuota(50);

        $user = $this->staff();
        $user->update(['storage_quota_bytes' => 5 * 1024 * 1024]);

        $this->assertSame(5 * 1024 * 1024, $this->quota()->limitFor($user));
    }

    /**
     * Zero on an account is an override meaning "unlimited", which a policy
     * default must not be able to overrule — that is the whole reason the
     * column is nullable rather than defaulting to 0.
     */
    public function test_a_zero_override_means_this_account_is_unlimited(): void
    {
        $this->setDefaultQuota(1);

        $user = $this->staff();
        $user->update(['storage_quota_bytes' => 0]);

        $this->assertSame(0, $this->quota()->limitFor($user));

        // And it is really unbounded, not merely reported as such.
        $this->fileIn($this->root($user), $user, 'big.pdf', 4096);
        $this->assertSame(1, File::query()->where('user_id', $user->id)->count());
    }

    // ---- What counts as used ----------------------------------------------

    public function test_usage_is_the_sum_of_the_account_own_files(): void
    {
        $user = $this->staff();
        $root = $this->root($user);

        $this->fileIn($root, $user, 'one.pdf', 8);
        $this->fileIn($root, $user, 'two.pdf', 16);

        $this->assertSame(24 * 1024, $this->quota()->usedBy($user));
    }

    public function test_somebody_else_storage_is_not_counted(): void
    {
        $user = $this->staff();
        $other = $this->staff();

        $this->fileIn($this->root($other), $other, 'theirs.pdf', 32);

        $this->assertSame(0, $this->quota()->usedBy($user));
    }

    /**
     * The decision the whole design turns on: counting only live files would
     * make the trash a place to keep things for free, so a quota would be
     * evaded by deleting rather than by tidying.
     */
    public function test_a_trashed_file_still_counts(): void
    {
        $user = $this->staff();
        $file = $this->fileIn($this->root($user), $user, 'notes.pdf', 16);

        app(FileManager::class)->delete($user, $file);

        $this->assertSoftDeleted('files', ['id' => $file->id]);
        $this->assertSame(16 * 1024, $this->quota()->usedBy($user));
    }

    /** Nothing prunes a version, so version 1's bytes are still on the disk. */
    public function test_a_superseded_version_still_counts(): void
    {
        $user = $this->staff();
        $file = $this->fileIn($this->root($user), $user, 'notes.pdf', 8);

        app(FileManager::class)->replace(
            $user,
            $file,
            UploadedFile::fake()->create('notes.pdf', 24, 'application/pdf'),
        );

        // 8 KB of history plus 24 KB current, not 24 alone.
        $this->assertSame(32 * 1024, $this->quota()->usedBy($user));
    }

    // ---- What is refused ---------------------------------------------------

    public function test_an_upload_past_the_allowance_is_refused(): void
    {
        $this->setDefaultQuota(1);

        $user = $this->staff();

        $this->expectException(ValidationException::class);

        $this->fileIn($this->root($user), $user, 'big.pdf', 2048);
    }

    public function test_a_refusal_writes_nothing(): void
    {
        $this->setDefaultQuota(1);

        $user = $this->staff();

        try {
            $this->fileIn($this->root($user), $user, 'big.pdf', 2048);
        } catch (ValidationException) {
            // expected
        }

        $this->assertSame(0, File::query()->withTrashed()->where('user_id', $user->id)->count());
        $this->assertSame(0, $this->quota()->usedBy($user));
    }

    /** The message has to name the remedy, because the trash is where the room went. */
    public function test_the_refusal_says_the_trash_counts(): void
    {
        $this->setDefaultQuota(1);

        $user = $this->staff();

        try {
            $this->fileIn($this->root($user), $user, 'big.pdf', 2048);
            $this->fail('The upload should have been refused.');
        } catch (ValidationException $refusal) {
            $message = implode(' ', $refusal->errors()['files'] ?? []);

            $this->assertStringContainsString('trash', $message);
            $this->assertStringContainsString('1 MB', $message);
        }
    }

    /** A file that fits is not refused, which is the other half of the bound. */
    public function test_an_upload_that_fits_is_stored(): void
    {
        $this->setDefaultQuota(1);

        $user = $this->staff();
        $this->fileIn($this->root($user), $user, 'small.pdf', 64);

        $this->assertSame(1, File::query()->where('user_id', $user->id)->count());
    }

    /**
     * A replacement adds bytes rather than swapping them, and it is charged to
     * the file's owner — so a near-full account cannot be topped up through the
     * one door that looks like it changes nothing.
     */
    public function test_a_replacement_is_bounded_too(): void
    {
        $this->setDefaultQuota(1);

        $user = $this->staff();
        $file = $this->fileIn($this->root($user), $user, 'notes.pdf', 900);

        $this->expectException(ValidationException::class);

        app(FileManager::class)->replace(
            $user,
            $file,
            UploadedFile::fake()->create('notes.pdf', 900, 'application/pdf'),
        );
    }

    /** Taking a copy is a write, so it cannot be the way around a quota. */
    public function test_a_copy_is_bounded_by_the_copier_allowance(): void
    {
        $this->setDefaultQuota(1);

        $owner = $this->staff();
        $owner->update(['storage_quota_bytes' => 0]);
        $file = $this->fileIn($this->root($owner), $owner, 'big.pdf', 2048);

        $taker = $this->staff();

        $this->expectException(ValidationException::class);

        app(FileStorage::class)->copy($file, $this->root($taker), $taker);
    }

    // ---- What the page is told ---------------------------------------------

    public function test_the_summary_reports_the_same_figures_as_the_refusal(): void
    {
        $this->setDefaultQuota(1);

        $user = $this->staff();
        $this->fileIn($this->root($user), $user, 'half.pdf', 512);

        $summary = $this->quota()->summaryFor($user);

        $this->assertSame(1024 * 1024, $summary['limit']);
        $this->assertSame(512 * 1024, $summary['used']);
        $this->assertSame(50, $summary['percent']);
        $this->assertSame('512 KB', $summary['used_label']);
        $this->assertSame('1 MB', $summary['limit_label']);
        $this->assertSame('512 KB', $summary['remaining_label']);
    }

    /**
     * An account that was over before the number was lowered has no negative
     * room, and a bar drawn from the percentage must not overflow its track.
     */
    public function test_an_account_already_over_reports_nothing_left(): void
    {
        $user = $this->staff();
        $this->fileIn($this->root($user), $user, 'big.pdf', 2048);

        $this->setDefaultQuota(1);

        $summary = $this->quota()->summaryFor($user);

        $this->assertSame(0, $summary['remaining']);
        $this->assertSame(100, $summary['percent']);
        $this->assertSame(0, $this->quota()->remainingFor($user));
    }

    public function test_my_files_is_told_the_allowance(): void
    {
        $this->setDefaultQuota(10);

        $user = $this->staff();

        $this->actingAs($user)->get('/files')
            ->assertInertia(fn ($page) => $page->where('storage.limit', 10 * 1024 * 1024));
    }

    // ---- Who sets it -------------------------------------------------------

    public function test_an_administrator_sets_an_account_own_allowance(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Roles::SUPERADMIN);

        $section = Section::factory()->create();
        $user = $this->staff();
        $user->update(['division_id' => $section->division_id, 'section_id' => $section->id]);

        $this->actingAs($admin)->put('/users/'.$user->id, [
            'employee_id' => $user->employee_id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'division_id' => $user->division_id,
            'section_id' => $user->section_id,
            'role' => Roles::STAFF,
            'storage_quota_mb' => 25,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(25 * 1024 * 1024, (int) $user->fresh()->storage_quota_bytes);
    }

    /**
     * The settings form sets the office-wide default, and a payload that does
     * not mention it leaves it alone — every other caller of that form predates
     * the field and must not silently reset the allowance.
     */
    public function test_the_office_default_is_set_from_the_upload_settings_form(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Roles::SUPERADMIN);

        $setting = UploadSetting::query()->sole();

        $this->actingAs($admin)->put('/upload-settings', [
            'min_size_kb' => $setting->min_size_kb,
            'max_size_kb' => $setting->max_size_kb,
            'allowed_types' => [['extension' => 'pdf', 'min_size_kb' => 0, 'max_size_kb' => 0]],
            'max_files_per_upload' => $setting->max_files_per_upload,
            'default_quota_mb' => 200,
            'max_archive_size_kb' => $setting->max_archive_size_kb,
            'max_archive_entries' => $setting->max_archive_entries,
            'max_extracted_kb' => $setting->max_extracted_kb,
            'max_archive_depth' => $setting->max_archive_depth,
        ])->assertSessionHasNoErrors();

        $this->assertSame(200 * 1024 * 1024, (int) UploadSetting::query()->sole()->default_quota_bytes);

        // And a payload with no mention of it changes nothing.
        $this->actingAs($admin)->put('/upload-settings', [
            'min_size_kb' => $setting->min_size_kb,
            'max_size_kb' => $setting->max_size_kb,
            'allowed_types' => [['extension' => 'pdf', 'min_size_kb' => 0, 'max_size_kb' => 0]],
            'max_files_per_upload' => $setting->max_files_per_upload,
            'max_archive_size_kb' => $setting->max_archive_size_kb,
            'max_archive_entries' => $setting->max_archive_entries,
            'max_extracted_kb' => $setting->max_extracted_kb,
            'max_archive_depth' => $setting->max_archive_depth,
        ])->assertSessionHasNoErrors();

        $this->assertSame(200 * 1024 * 1024, (int) UploadSetting::query()->sole()->default_quota_bytes);
    }

    /** A blank field is "the office default", not "nothing at all". */
    public function test_a_blank_allowance_clears_the_override(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Roles::SUPERADMIN);

        $section = Section::factory()->create();
        $user = $this->staff();
        $user->update([
            'division_id' => $section->division_id,
            'section_id' => $section->id,
            'storage_quota_bytes' => 25 * 1024 * 1024,
        ]);

        $this->actingAs($admin)->put('/users/'.$user->id, [
            'employee_id' => $user->employee_id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'division_id' => $user->division_id,
            'section_id' => $user->section_id,
            'role' => Roles::STAFF,
            'storage_quota_mb' => '',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertNull($user->fresh()->storage_quota_bytes);
    }
}
