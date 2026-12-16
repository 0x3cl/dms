<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\File;
use App\Models\User;
use App\Services\Files\DuplicateFinder;
use App\Services\Files\FileStorage;
use App\Services\Files\FolderService;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * The same bytes, filed more than once.
 *
 * The property worth holding is not that duplicates are *found* — a grouped
 * query over an indexed column can hardly fail — but that finding one never
 * becomes a way to learn about a file you may not see. An upload box that
 * answers "those bytes are already filed as PTRI-…" for any file at all is an
 * oracle for the contents of the register, which is precisely what the three
 * classification levels exist to prevent.
 */
class DuplicateDetectionTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Roles::STAFF);

        return $user;
    }

    /**
     * A real stored file, then its checksum forced — the bytes are irrelevant
     * to what is under test and `UploadedFile::fake()` would give every one of
     * them the same hash anyway.
     */
    private function fileFor(User $owner, string $checksum, string $name = 'scan.pdf'): File
    {
        $folder = app(FolderService::class)->rootFor($owner);

        $file = app(FileStorage::class)->store(
            UploadedFile::fake()->create($name, 2, 'application/pdf'),
            $folder,
            $owner,
        );

        $file->forceFill(['checksum' => $checksum, 'size_bytes' => 2048])->save();

        return $file->fresh();
    }

    private function finder(): DuplicateFinder
    {
        return app(DuplicateFinder::class);
    }

    public function test_identical_bytes_in_your_own_storage_are_matched(): void
    {
        $user = $this->staff();
        $first = $this->fileFor($user, str_repeat('a', 64), 'first.pdf');
        $second = $this->fileFor($user, str_repeat('a', 64), 'second.pdf');

        $matches = $this->finder()->matchesFor($second->checksum, $user, $second->id);

        $this->assertSame([$first->id], $matches->pluck('id')->all());
    }

    public function test_different_bytes_are_not_matched(): void
    {
        $user = $this->staff();
        $this->fileFor($user, str_repeat('a', 64), 'first.pdf');
        $other = $this->fileFor($user, str_repeat('b', 64), 'second.pdf');

        $this->assertTrue($this->finder()->matchesFor($other->checksum, $user, $other->id)->isEmpty());
    }

    /**
     * The disclosure rule, and the reason this goes through `scopeVisible()`
     * rather than querying the column directly.
     */
    public function test_a_match_in_somebody_elses_private_storage_is_not_reported(): void
    {
        $stranger = $this->staff();
        $this->fileFor($stranger, str_repeat('c', 64), 'theirs.pdf');

        $user = $this->staff();
        $mine = $this->fileFor($user, str_repeat('c', 64), 'mine.pdf');

        $this->assertTrue($this->finder()->matchesFor($mine->checksum, $user, $mine->id)->isEmpty());
        $this->assertNull($this->finder()->noticeFor($mine, $user));
    }

    public function test_a_file_never_matches_itself(): void
    {
        $user = $this->staff();
        $only = $this->fileFor($user, str_repeat('d', 64));

        $this->assertTrue($this->finder()->matchesFor($only->checksum, $user, $only->id)->isEmpty());
    }

    public function test_a_file_with_no_checksum_matches_nothing(): void
    {
        $user = $this->staff();
        $this->fileFor($user, str_repeat('e', 64));

        $this->assertTrue($this->finder()->matchesFor(null, $user)->isEmpty());
    }

    /** The notice names the tracking code, which is the handle people quote. */
    public function test_the_notice_names_a_tracked_match_by_its_code(): void
    {
        $user = $this->staff();
        $first = $this->fileFor($user, str_repeat('f', 64), 'first.pdf');
        $document = Document::factory()->create([
            'user_id' => $user->id,
            'uploader_name' => $user->name,
            'file_id' => $first->id,
            'visibility' => 'private',
        ]);
        $second = $this->fileFor($user, str_repeat('f', 64), 'second.pdf');

        $notice = $this->finder()->noticeFor($second, $user);

        $this->assertNotNull($notice);
        $this->assertStringContainsString($document->code, $notice);
    }

    // --------------------------------------------------------- the report

    public function test_the_report_groups_only_what_repeats(): void
    {
        $user = $this->staff();
        $this->fileFor($user, str_repeat('g', 64), 'a.pdf');
        $this->fileFor($user, str_repeat('g', 64), 'b.pdf');
        $this->fileFor($user, str_repeat('h', 64), 'alone.pdf');

        $groups = $this->finder()->groupsFor($user, everyone: false);

        $this->assertCount(1, $groups);
        $this->assertSame(2, $groups[0]['count']);
        // One copy is not waste: somebody has to be able to open the file.
        $this->assertSame(2048, $groups[0]['reclaimable']);
    }

    public function test_the_report_is_this_accounts_storage_unless_widened(): void
    {
        $stranger = $this->staff();
        $this->fileFor($stranger, str_repeat('i', 64), 'theirs-1.pdf');
        $this->fileFor($stranger, str_repeat('i', 64), 'theirs-2.pdf');

        $user = $this->staff();

        $this->assertSame([], $this->finder()->groupsFor($user, everyone: false));
        $this->assertCount(1, $this->finder()->groupsFor($user, everyone: true));
    }

    public function test_the_page_opens_for_an_ordinary_account(): void
    {
        $user = $this->staff();

        $this->actingAs($user)->get('/files/duplicates')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('files/duplicates', false)
                ->where('scope', 'mine')
                ->where('canBrowseEveryone', false));
    }

    /**
     * The widening is refused by the controller, not hidden by the page: a
     * `scope=everyone` typed into the address bar must answer the same thing
     * as the button that is not there.
     */
    public function test_asking_for_everyone_without_the_grant_falls_back_to_your_own(): void
    {
        $stranger = $this->staff();
        $this->fileFor($stranger, str_repeat('j', 64), 'theirs-1.pdf');
        $this->fileFor($stranger, str_repeat('j', 64), 'theirs-2.pdf');

        $this->actingAs($this->staff())->get('/files/duplicates?scope=everyone')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('files/duplicates', false)
                ->where('scope', 'mine')
                ->where('groups', []));
    }

    public function test_an_administrator_may_widen_to_everyones_storage(): void
    {
        $stranger = $this->staff();
        $this->fileFor($stranger, str_repeat('k', 64), 'theirs-1.pdf');
        $this->fileFor($stranger, str_repeat('k', 64), 'theirs-2.pdf');

        $admin = User::factory()->create();
        $admin->assignRole(Roles::SUPERADMIN);

        $this->actingAs($admin)->get('/files/duplicates?scope=everyone')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('files/duplicates', false)
                ->where('scope', 'everyone')
                ->has('groups', 1));
    }
}
