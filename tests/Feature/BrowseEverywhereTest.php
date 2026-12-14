<?php

namespace Tests\Feature;

use App\Enums\FileVisibility;
use App\Http\Controllers\FileManagerController;
use App\Models\File;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Services\Files\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Browse Storage is one tree, rooted at the accounts.
 *
 * The screen answers "what is in this person's storage", one person at a
 * time, which is the right question once you know whose filing you are
 * looking at — and had no answer at all for the step before that, so it
 * opened on a prompt to use a control above it.
 *
 * `/accounts` is that step: the people, as folders. Opening one walks that
 * account's real tree with the machinery that already exists, which is why
 * most of what is asserted here is about the root and the way back out of
 * it — everything below the first click is `FileListingTest`'s contract,
 * not this file's.
 *
 * The property that matters most is that this is a **view**, not a grant:
 * the counts on a card and the rows inside an account are both
 * `scopeVisible()`, so the tests that earn their place are the ones
 * asserting it hands nothing to somebody who could not already have it.
 */
class BrowseEverywhereTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(FileStorage::DISK);
    }

    /**
     * `users.name` is derived from `first_name` and `last_name` by a saving
     * hook, so a factory override of `name` is silently overwritten. Named
     * people here because the root is a list of them and the assertions are
     * about their order and their matching.
     */
    private function fileFor(User $owner, string $name, FileVisibility $visibility = FileVisibility::Private): File
    {
        $folder = app(FolderService::class)->rootFor($owner);

        $file = app(FileStorage::class)->store(
            UploadedFile::fake()->create($name, 8, 'application/pdf'),
            $folder,
            $owner,
        );

        $file->update(['visibility' => $visibility->value]);

        return $file;
    }

    /** @return array<string, mixed> */
    private function props(string $url, User $as): array
    {
        return $this->actingAs($as)->get($url)->assertOk()->viewData('page')['props'];
    }

    /** @param  array<string, mixed>  $props */
    private function accountNames(array $props): array
    {
        return array_column($props['accounts'] ?? [], 'name');
    }

    /**
     * One account's card, found by the name on it.
     *
     * By name rather than by index, because the viewer's own bucket leads the
     * list — so a test reading `accounts[0]` asserts the sort order as well as
     * whatever it meant to assert, and fails for the wrong reason when that
     * order changes.
     *
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    private function cardFor(array $props, string $name): array
    {
        foreach ($props['accounts'] ?? [] as $card) {
            if ($card['name'] === $name) {
                return $card;
            }
        }

        $this->fail("No account card for [{$name}]. Saw: ".implode(', ', $this->accountNames($props)));
    }

    /** @param  array<string, mixed>  $props */
    private function fileNames(array $props): array
    {
        return array_column($props['files']['data'] ?? [], 'name');
    }

    // ------------------------------------------------------------- the root

    /**
     * Arriving with no query string lands on the root, not on a prompt.
     *
     * That is the whole correction: a screen whose first state is "use the
     * control above" has no first state.
     */
    public function test_the_screen_opens_on_the_accounts(): void
    {
        $admin = User::factory()->superadmin()->create();

        $this->fileFor(User::factory()->create(['first_name' => 'Ana', 'last_name' => 'Reyes']), 'alpha.pdf');
        $this->fileFor(User::factory()->create(['first_name' => 'Ben', 'last_name' => 'Cruz']), 'beta.pdf');

        $props = $this->props('/files/browse', $admin);

        $this->assertTrue($props['everywhere']);
        $this->assertSame([$admin->name, 'Ana Reyes', 'Ben Cruz'], $this->accountNames($props));
    }

    /** The sentinel is still an address, because every breadcrumb climbs to it. */
    public function test_the_sentinel_reaches_the_same_root(): void
    {
        $admin = User::factory()->superadmin()->create();
        $this->fileFor(User::factory()->create(['first_name' => 'Ana', 'last_name' => 'Reyes']), 'alpha.pdf');

        $props = $this->props('/files/browse?owner=all', $admin);

        $this->assertTrue($props['everywhere']);
        $this->assertSame([$admin->name, 'Ana Reyes'], $this->accountNames($props));
    }

    /**
     * The root lists accounts and nothing else.
     *
     * The flat list of every file in the institute that this replaced placed
     * nothing in a tree: a row said a file existed and never where it sat.
     */
    public function test_the_root_lists_no_files(): void
    {
        $admin = User::factory()->superadmin()->create();
        $this->fileFor(User::factory()->create(), 'alpha.pdf');

        $props = $this->props('/files/browse', $admin);

        $this->assertNull($props['files']);
        $this->assertSame([], $props['folders']);
    }

    /**
     * A card states what this viewer may open, not what the account holds.
     *
     * A count is a disclosure about a container, which is why the folder
     * delete-preview resolves its subjects too.
     */
    public function test_a_card_counts_through_the_same_scope(): void
    {
        $admin = User::factory()->superadmin()->create();
        $owner = User::factory()->create();

        $root = app(FolderService::class)->rootFor($owner);
        app(FolderService::class)->create($owner, $root, 'Reports');
        $this->fileFor($owner, 'alpha.pdf');
        $this->fileFor($owner, 'beta.pdf');

        /*
         * By name, not by position. The viewer's own bucket leads the list, so
         * `[0]` is the administrator's own empty storage — and a test that
         * reads a card by index is asserting the sort order as much as the
         * count, which is two facts in one assertion.
         */
        $card = $this->cardFor($this->props('/files/browse', $admin), $owner->name);

        $this->assertSame(2, $card['files']);
        // The account's own root is excluded: everybody has one, nobody sees
        // it, and counting it would report a folder against flat storage.
        $this->assertSame(1, $card['folders']);
        $this->assertGreaterThan(0, $card['bytes']);
    }

    /**
     * The viewer's own bucket is one of the accounts, and it leads them.
     *
     * This reverses what the screen first did, and the reason is the breadcrumb
     * rather than a preference about tidiness. Every path on Browse Storage
     * climbs to the root, and `file-manager.md` already describes the viewer's
     * **own** account folder as reachable here — resolved by ownership rather
     * than by `files.manage`, so the rows carry what ownership carries. A root
     * that listed everyone except the person reading it had one folder nothing
     * could climb back to.
     *
     * It is marked rather than merely present: the card says "Your bucket" and
     * the owner filter says "(You)", so nobody reads their own filing as
     * somebody else's.
     */
    public function test_the_viewer_leads_the_accounts_and_is_marked(): void
    {
        $admin = User::factory()->superadmin()->create(['first_name' => 'Admin', 'last_name' => 'Himself']);

        $this->fileFor($admin, 'mine.pdf');
        $this->fileFor(User::factory()->create(['first_name' => 'Ana', 'last_name' => 'Reyes']), 'theirs.pdf');

        $props = $this->props('/files/browse', $admin);

        $this->assertSame(['Admin Himself', 'Ana Reyes'], $this->accountNames($props));
        $this->assertTrue($this->cardFor($props, 'Admin Himself')['you']);
        $this->assertFalse($this->cardFor($props, 'Ana Reyes')['you']);
    }

    /** At the root the people are the list, so the search narrows people. */
    public function test_the_search_narrows_the_accounts(): void
    {
        $admin = User::factory()->superadmin()->create();

        $this->fileFor(User::factory()->create(['first_name' => 'Ana', 'last_name' => 'Reyes']), 'alpha.pdf');
        $this->fileFor(User::factory()->create(['first_name' => 'Ben', 'last_name' => 'Cruz']), 'beta.pdf');

        $this->assertSame(
            ['Ben Cruz'],
            $this->accountNames($this->props('/files/browse?owner=all&search=cruz', $admin)),
        );
    }

    /**
     * A closed account keeps its storage and is still reachable here — this
     * is the one screen left that can reach it — and says what it is.
     */
    public function test_a_closed_account_is_still_a_folder_and_is_marked(): void
    {
        $admin = User::factory()->superadmin()->create();
        $owner = User::factory()->create(['first_name' => 'Ana', 'last_name' => 'Reyes']);

        $this->fileFor($owner, 'theirs.pdf');
        $owner->delete();

        $card = $this->cardFor($this->props('/files/browse', $admin), 'Ana Reyes');

        $this->assertTrue($card['closed']);
    }

    /**
     * There is no empty root, because the viewer is always one of the accounts.
     *
     * The screen used to fall back to an empty state when nothing else was in
     * reach. Once the viewer's own bucket joined the list that state became
     * unreachable — every account has a root, and the person reading the page
     * is always an account — so what this asserts is the *new* floor: an
     * administrator with nobody else's storage to read still lands somewhere
     * navigable, holding their own and nothing else.
     *
     * `everywhere` is therefore true here where it was once false. The guard
     * behind it (`$owners->isNotEmpty()`) can no longer be false; it is left in
     * place as a cheap assertion rather than removed, but nothing should be
     * built on the branch it protects.
     */
    public function test_the_root_always_holds_at_least_the_viewer(): void
    {
        $admin = User::factory()->superadmin()->create();

        $props = $this->props('/files/browse', $admin);

        $this->assertTrue($props['everywhere']);
        $this->assertSame([$admin->name], $this->accountNames($props));
    }

    // --------------------------------------------------------- the way down

    public function test_opening_an_account_walks_its_own_tree(): void
    {
        $admin = User::factory()->superadmin()->create();
        $owner = User::factory()->create();

        $this->fileFor($owner, 'theirs.pdf');

        $props = $this->props('/files/browse?owner='.$owner->public_id, $admin);

        $this->assertFalse($props['everywhere']);
        $this->assertNotNull($props['owner']);
        $this->assertContains('theirs.pdf', $this->fileNames($props));
    }

    /**
     * And keeps walking: a subfolder is reached through the same `folder`
     * parameter every other file screen uses, with the breadcrumb naming the
     * way back.
     */
    public function test_a_subfolder_is_reached_and_breadcrumbed(): void
    {
        $admin = User::factory()->superadmin()->create();
        $owner = User::factory()->create();

        $root = app(FolderService::class)->rootFor($owner);
        $inner = app(FolderService::class)->create($owner, $root, 'Reports');

        $file = app(FileStorage::class)->store(
            UploadedFile::fake()->create('buried.pdf', 8, 'application/pdf'),
            $inner,
            $owner,
        );

        $props = $this->props(
            '/files/browse?owner='.$owner->public_id.'&folder='.$inner->public_id,
            $admin,
        );

        $this->assertContains($file->name, $this->fileNames($props));
        $this->assertSame(['Reports'], array_column($props['breadcrumbs'], 'name'));
    }

    // ------------------------------------------------------------- not a grant

    /**
     * The gate is the route's, and it has not moved.
     *
     * Browse Storage is reached by `files.manage` — the administrator's read
     * across other people's storage — and the accounts root is a different
     * arrangement of that same screen, not a second door into it.
     */
    public function test_an_ordinary_account_is_refused_the_whole_screen(): void
    {
        $this->fileFor(User::factory()->create(), 'private.pdf');

        $this->actingAs(User::factory()->create())
            ->get('/files/browse')
            ->assertForbidden();
    }

    /**
     * Worth asserting as the *positive* it is rather than dressing it as a
     * restriction: an administrator's read reaches a confidential item too,
     * because that is what the administrator clause has always said.
     */
    public function test_the_administrators_read_spans_every_level(): void
    {
        $admin = User::factory()->superadmin()->create();
        $stranger = User::factory()->create();

        $this->fileFor($stranger, 'open.pdf', FileVisibility::PublicItem);
        $this->fileFor($stranger, 'sealed.pdf', FileVisibility::Confidential);

        $names = $this->fileNames($this->props('/files/browse?owner='.$stranger->public_id, $admin));

        $this->assertContains('open.pdf', $names);
        $this->assertContains('sealed.pdf', $names);
    }

    public function test_a_guest_cannot_reach_it(): void
    {
        $this->get('/files/browse')->assertRedirect('/login');
    }

    /**
     * `all` is a sentinel in the same parameter as a real `public_id`, so it
     * must never be mistaken for an account. It cannot be: a public id is 26
     * characters.
     */
    public function test_the_sentinel_cannot_be_an_account(): void
    {
        $this->assertNotSame(
            26,
            strlen(FileManagerController::EVERY_OWNER),
            'The accounts-root sentinel is the length of a public_id and could collide with one.',
        );

        $this->assertSame(0, User::query()->where('public_id', 'all')->count());
    }
}
