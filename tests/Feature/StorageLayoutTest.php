<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\File;
use App\Models\User;
use App\Services\Files\FilePathFactory;
use App\Services\Files\FileStorage;
use App\Services\Files\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Where bytes land, and the housekeeping that keeps it true.
 *
 * The path scheme is `{section}/{YYYY}/{MM}/{generated name}`. Two properties
 * are worth a test each and the rest follows from them: **no user input ever
 * reaches a path**, which is the security property, and **everything one file
 * occupies sits in one directory**, which is the maintenance one.
 *
 * The sweeps are tested for what they refuse as much as for what they take. A
 * command that deletes bytes is only as good as the cases where it declines
 * to.
 */
class StorageLayoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(FileStorage::DISK);
    }

    private function upload(User $owner, string $name, string $mime = 'application/pdf'): File
    {
        return app(FileStorage::class)->store(
            UploadedFile::fake()->create($name, 8, $mime),
            app(FolderService::class)->rootFor($owner),
            $owner,
        );
    }

    // ------------------------------------------------------------- the paths

    public function test_a_file_is_filed_under_the_month_it_arrived(): void
    {
        Carbon::setTestNow('2026-03-09 10:00:00');

        $file = $this->upload(User::factory()->create(), 'report.pdf');

        $this->assertSame("files/2026/03/{$file->public_id}.pdf", $file->storage_path);
        Storage::disk(FileStorage::DISK)->assertExists($file->storage_path);
    }

    /**
     * The security property, and the reason the scheme can be changed at all
     * without re-auditing it: there is no input to sanitise.
     */
    public function test_no_part_of_an_uploaded_name_reaches_the_path(): void
    {
        $file = $this->upload(User::factory()->create(), '../../etc/passwd.pdf');

        $this->assertStringNotContainsString('..', $file->storage_path);
        $this->assertStringNotContainsString('passwd', $file->storage_path);
        $this->assertSame($file->public_id.'.pdf', basename($file->storage_path));
        // The name the person typed survives where it belongs, as metadata.
        $this->assertStringContainsString('passwd', (string) $file->original_name);
    }

    /**
     * The property the hash shard had, deliberately kept: a version and a
     * thumbnail take the **file's** month, not the month they were written,
     * so everything one file occupies is one directory listing.
     */
    public function test_a_version_lands_beside_the_file_it_supersedes(): void
    {
        Carbon::setTestNow('2026-03-09 10:00:00');
        $file = $this->upload(User::factory()->create(), 'report.pdf');

        Carbon::setTestNow('2026-09-01 10:00:00');
        $paths = app(FilePathFactory::class);

        $this->assertSame(dirname($file->storage_path), dirname($paths->forVersion($file, 2, 'pdf')));
        $this->assertSame(dirname($file->storage_path), dirname($paths->thumbnailFor($file)));
        $this->assertSame("files/2026/03/{$file->public_id}-v2.pdf", $paths->forVersion($file, 2, 'pdf'));
    }

    /** Version 1 carries no segment: a file with no history reads as one file. */
    public function test_version_one_has_no_suffix(): void
    {
        $file = $this->upload(User::factory()->create(), 'report.pdf');

        $this->assertStringNotContainsString('-v1', $file->storage_path);
    }

    public function test_each_kind_of_byte_has_its_own_section(): void
    {
        $paths = app(FilePathFactory::class);
        $file = $this->upload(User::factory()->create(), 'report.pdf');

        $this->assertStringStartsWith(FilePathFactory::FILES.'/', $paths->for($file));
        $this->assertStringStartsWith(FilePathFactory::TMP.'/', $paths->scratch('zip'));
        $this->assertSame([FilePathFactory::FILES, FilePathFactory::TMP], FilePathFactory::SECTIONS);
    }

    /**
     * A label sits in the same directory as the bytes it labels, so
     * "what does this document occupy on disk" is one listing.
     */
    public function test_a_label_is_filed_beside_the_file_it_labels(): void
    {
        Carbon::setTestNow('2026-03-09 10:00:00');
        $file = $this->upload(User::factory()->create(), 'report.pdf');

        $document = Document::factory()->create([
            'file_id' => $file->id,
            'qr_code_path' => 'MEMO-20260309-0004.png',
        ]);

        $path = app(FilePathFactory::class)->labelFor($document);

        $this->assertSame(dirname($file->storage_path), dirname($path));
        $this->assertSame('files/2026/03/MEMO-20260309-0004.png', $path);
    }

    /**
     * It takes the **file's** month, not its own.
     *
     * A file tracked from My Files weeks after it was uploaded would
     * otherwise have its label in a different month from its bytes, which is
     * the whole property this is for.
     */
    public function test_a_label_follows_its_file_rather_than_its_document(): void
    {
        Carbon::setTestNow('2026-03-09 10:00:00');
        $file = $this->upload(User::factory()->create(), 'report.pdf');

        Carbon::setTestNow('2026-07-20 10:00:00');
        $document = Document::factory()->create([
            'file_id' => $file->id,
            'qr_code_path' => 'MEMO-20260720-0001.png',
        ]);

        $this->assertSame(
            'files/2026/03/MEMO-20260720-0001.png',
            app(FilePathFactory::class)->labelFor($document),
        );
    }

    /**
     * The column stays the bare file name it has always been: it is the key
     * `downloadQr()` matches a requested name against before it touches the
     * disk, and it travels as one URL segment.
     */
    public function test_only_the_directory_is_derived(): void
    {
        $document = Document::factory()->create(['qr_code_path' => 'MEMO-20260309-0004.png']);

        $this->assertStringNotContainsString('/', (string) $document->qr_code_path);
        $this->assertSame(
            'MEMO-20260309-0004.png',
            basename(app(FilePathFactory::class)->labelFor($document)),
        );
    }

    /** A document whose file is gone falls back to its own month. */
    public function test_a_label_with_no_file_falls_back_to_the_documents_date(): void
    {
        $document = Document::factory()->create([
            'file_id' => null,
            'qr_code_path' => 'MEMO-20260309-0004.png',
            'created_at' => Carbon::parse('2026-03-09 10:00:00'),
        ]);

        $this->assertSame(
            'files/2026/03/MEMO-20260309-0004.png',
            app(FilePathFactory::class)->labelFor($document),
        );
    }

    /**
     * The leak this closed: a label is the one artefact of a document that
     * is not a `files` row, so `FileStorage::delete()` never reached it and
     * every purge left a branded PNG behind forever.
     */
    public function test_a_label_is_not_swept_as_an_orphan(): void
    {
        $file = $this->upload(User::factory()->create(), 'report.pdf');
        $document = Document::factory()->create([
            'file_id' => $file->id,
            'qr_code_path' => 'MEMO-20260309-0004.png',
        ]);

        $disk = Storage::disk(FileStorage::DISK);
        $label = app(FilePathFactory::class)->labelFor($document);
        $disk->put($label, 'label bytes');

        $this->artisan('files:purge', ['--disk' => true])->assertSuccessful();

        $disk->assertExists($label);
    }

    public function test_reorganize_brings_a_label_to_its_file(): void
    {
        Carbon::setTestNow('2026-03-09 10:00:00');

        $file = $this->upload(User::factory()->create(), 'report.pdf');
        $document = Document::factory()->create([
            'file_id' => $file->id,
            'qr_code_path' => 'MEMO-20260309-0004.png',
        ]);

        $disk = Storage::disk(FileStorage::DISK);
        $disk->put('qrcodes/MEMO-20260309-0004.png', 'label bytes');

        $this->artisan('files:reorganize', ['--apply' => true])->assertSuccessful();

        $disk->assertExists('files/2026/03/MEMO-20260309-0004.png');
        $disk->assertMissing('qrcodes/MEMO-20260309-0004.png');
    }

    // -------------------------------------------------------- the disk sweep

    public function test_the_disk_sweep_removes_bytes_no_row_points_at(): void
    {
        $file = $this->upload(User::factory()->create(), 'kept.pdf');
        $disk = Storage::disk(FileStorage::DISK);
        $disk->put('files/2020/01/abandoned.pdf', 'nothing points here');

        $this->artisan('files:purge', ['--disk' => true])->assertSuccessful();

        $disk->assertMissing('files/2020/01/abandoned.pdf');
        $disk->assertExists($file->storage_path);
    }

    /** A dry run is a report, and this one deletes bytes, so it matters. */
    public function test_a_dry_run_removes_nothing(): void
    {
        $disk = Storage::disk(FileStorage::DISK);
        $disk->put('files/2020/01/abandoned.pdf', 'nothing points here');

        $this->artisan('files:purge', ['--disk' => true, '--dry-run' => true])->assertSuccessful();

        $disk->assertExists('files/2020/01/abandoned.pdf');
    }

    /**
     * The guard that matters most.
     *
     * An empty reference set means a failed query or an unmigrated database
     * far more often than it means an empty store, and acting on it would
     * erase everything.
     */
    public function test_it_refuses_to_sweep_when_nothing_is_referenced(): void
    {
        $disk = Storage::disk(FileStorage::DISK);
        $disk->put('files/2020/01/orphan.pdf', 'bytes');

        $this->artisan('files:purge', ['--disk' => true])->assertSuccessful();

        $disk->assertExists('files/2020/01/orphan.pdf');
    }

    /** A thumbnail is referenced by its file, not by a column of its own. */
    public function test_a_thumbnail_is_not_swept_as_an_orphan(): void
    {
        $file = $this->upload(User::factory()->create(), 'picture.png', 'image/png');
        $file->update(['has_thumbnail' => true]);

        $disk = Storage::disk(FileStorage::DISK);
        $thumbnail = app(FilePathFactory::class)->thumbnailFor($file->fresh());
        $disk->put($thumbnail, 'thumb bytes');

        $this->artisan('files:purge', ['--disk' => true])->assertSuccessful();

        $disk->assertExists($thumbnail);
    }

    /** Scratch answers to age, because no row ever points at it. */
    public function test_fresh_scratch_survives_the_sweep(): void
    {
        $this->upload(User::factory()->create(), 'kept.pdf');

        $disk = Storage::disk(FileStorage::DISK);
        $disk->put('tmp/zip-abc.zip', 'in flight');

        $this->artisan('files:purge', ['--disk' => true])->assertSuccessful();

        $disk->assertExists('tmp/zip-abc.zip');
    }

    // --------------------------------------------------------- the migration

    public function test_reorganize_moves_a_legacy_path_and_repoints_the_row(): void
    {
        Carbon::setTestNow('2026-03-09 10:00:00');

        $file = $this->upload(User::factory()->create(), 'report.pdf');
        $disk = Storage::disk(FileStorage::DISK);

        // Put it back where the hash-shard scheme would have left it.
        $legacy = substr($file->public_id, 0, 2).'/'.$file->public_id.'.pdf';
        $disk->move($file->storage_path, $legacy);
        $file->forceFill(['storage_path' => $legacy])->saveQuietly();

        $this->artisan('files:reorganize', ['--apply' => true])->assertSuccessful();

        $expected = "files/2026/03/{$file->public_id}.pdf";
        $this->assertSame($expected, $file->fresh()->storage_path);
        $disk->assertExists($expected);
        $disk->assertMissing($legacy);
    }

    public function test_reorganize_is_a_dry_run_by_default(): void
    {
        $file = $this->upload(User::factory()->create(), 'report.pdf');
        $disk = Storage::disk(FileStorage::DISK);

        $legacy = substr($file->public_id, 0, 2).'/'.$file->public_id.'.pdf';
        $disk->move($file->storage_path, $legacy);
        $file->forceFill(['storage_path' => $legacy])->saveQuietly();

        $this->artisan('files:reorganize')->assertSuccessful();

        $this->assertSame($legacy, $file->fresh()->storage_path);
        $disk->assertExists($legacy);
    }

    /** Running it twice must not be different from running it once. */
    public function test_reorganize_is_idempotent(): void
    {
        $file = $this->upload(User::factory()->create(), 'report.pdf');

        $this->artisan('files:reorganize', ['--apply' => true])->assertSuccessful();
        $this->artisan('files:reorganize', ['--apply' => true])->assertSuccessful();

        Storage::disk(FileStorage::DISK)->assertExists($file->fresh()->storage_path);
    }

    /**
     * A row whose bytes are missing keeps its column.
     *
     * Rewriting it to a path with nothing at it would turn a recoverable
     * gap into a row that confidently points at the wrong place.
     */
    public function test_reorganize_leaves_a_row_with_no_bytes_alone(): void
    {
        $file = $this->upload(User::factory()->create(), 'report.pdf');
        $original = $file->storage_path;

        Storage::disk(FileStorage::DISK)->delete($original);
        $file->forceFill(['storage_path' => 'xx/gone.pdf'])->saveQuietly();

        $this->artisan('files:reorganize', ['--apply' => true])->assertSuccessful();

        $this->assertSame('xx/gone.pdf', $file->fresh()->storage_path);
    }
}
