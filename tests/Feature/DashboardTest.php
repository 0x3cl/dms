<?php

namespace Tests\Feature;

use App\Enums\DocumentAction;
use App\Models\Document;
use App\Models\DocumentLog;
use App\Models\File;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Services\Files\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The dashboard's figures.
 *
 * It had no cover at all, which is how it came to count public and private
 * documents and leave confidential uncounted anywhere on the screen — the
 * same shape as the "ended" count that sat at zero for months because
 * nothing depended on the answer. These assert the two properties that make
 * a summary trustworthy: every level is reported, and a quiet day is
 * reported as a quiet day rather than closed up.
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        Storage::fake('public');
    }

    /**
     * A real stored file, through the real storage service: there is no
     * factory for `files`, and inventing one here would be a second statement
     * of what a stored row looks like.
     */
    private function fileFor(User $owner, int $bytes): File
    {
        $file = app(FileStorage::class)->store(
            UploadedFile::fake()->create('notes.pdf', 8, 'application/pdf'),
            app(FolderService::class)->rootFor($owner),
            $owner,
        );

        $file->forceFill(['size_bytes' => $bytes])->save();

        return $file;
    }

    private function document(User $owner, string $visibility): Document
    {
        return Document::factory()
            ->ofType('CONFID')
            ->for($owner)
            ->create([
                'uploader_name' => $owner->name,
                'visibility' => $visibility,
            ]);
    }

    public function test_the_classification_breakdown_names_every_level(): void
    {
        $user = User::factory()->create();

        $this->document($user, 'public');
        $this->document($user, 'confidential');
        $this->document($user, 'confidential');

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(function ($page) {
                $levels = collect($page->toArray()['props']['classification'])
                    ->pluck('total', 'level');

                // Private is zero and is *present*: a breakdown that drops its
                // empty rows reads as a complete picture of a narrower set.
                $this->assertSame(1, $levels['public']);
                $this->assertSame(0, $levels['private']);
                $this->assertSame(2, $levels['confidential']);
            });
    }

    public function test_the_breakdown_counts_only_this_persons_filing(): void
    {
        $user = User::factory()->create();
        $this->document(User::factory()->create(), 'public');

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('stats.uploaded', 0)
                ->where('classification.0.total', 0));
    }

    public function test_the_activity_chart_keeps_a_day_on_which_nothing_happened(): void
    {
        $user = User::factory()->create();
        $document = $this->document($user, 'public');

        // The factory's own upload row is whatever it is; this test asserts
        // the *shape*, which is the part a chart cannot get wrong quietly.
        DocumentLog::query()->delete();

        DocumentLog::record($document, DocumentAction::Viewed, $user);

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertInertia(function ($page) {
                $activity = $page->toArray()['props']['activity'];

                $this->assertCount(14, $activity['days']);
                $this->assertSame(1, $activity['total']);
                // Today is the last column, and the thirteen before it are
                // present and empty rather than absent.
                $this->assertSame(1, $activity['days'][13]['total']);
                $this->assertSame(0, $activity['days'][0]['total']);
            });
    }

    public function test_readership_excludes_the_reader_and_counts_everyone_else(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create(['first_name' => 'Rosa', 'last_name' => 'Mabini']);
        $document = $this->document($user, 'public');

        DocumentLog::query()->delete();

        DocumentLog::record($document, DocumentAction::Viewed, $user);
        DocumentLog::record($document, DocumentAction::Viewed, $other);
        DocumentLog::record($document, DocumentAction::Downloaded, $other);

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertInertia(function ($page) use ($other) {
                $readers = $page->toArray()['props']['readers'];

                // Opening your own document is not readership, and left in it
                // is almost always the top row.
                $this->assertCount(1, $readers);
                $this->assertSame($other->name, $readers[0]['name']);
                $this->assertSame(2, $readers[0]['opens']);
            });
    }

    public function test_the_waiting_list_drops_a_document_once_it_is_acknowledged(): void
    {
        $uploader = User::factory()->create();
        $reader = User::factory()->create();

        $document = $this->document($uploader, 'private');
        $document->recipients()->attach($reader);

        $this->actingAs($reader)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page->has('awaiting', 1));

        DocumentLog::record($document, DocumentAction::Received, $reader);

        $this->actingAs($reader)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page->has('awaiting', 0));
    }

    public function test_the_office_totals_follow_the_all_documents_grant(): void
    {
        // Staff holds `documents-all.read` — the register's All tab is what
        // that grant names — so the narrow case has to be built rather than
        // taken from the factory's default.
        $narrow = Role::findOrCreate('Filing Only', 'web');
        $narrow->syncPermissions([Permission::findOrCreate('documents.read', 'web')]);

        $withoutGrant = User::factory()->create();
        $withoutGrant->syncRoles([$narrow]);

        // A gate and not a hidden element: the figure is absent from the
        // payload, not merely absent from the template.
        $this->actingAs($withoutGrant)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('office', null));

        $this->actingAs(User::factory()->create())
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page->has('office.documents')
                ->has('office.people')
                ->has('office.storage_bytes'));
    }

    public function test_the_doors_offered_follow_the_grants_that_open_them(): void
    {
        /*
         * Nothing on this page is anybody else's data, so these decide only
         * what is *offered*. A tile linking to a route that answers 403 is the
         * sidebar's own rule read backwards — capability on screen that is not
         * there — which is why the page is told rather than left to read
         * `auth.permissions`, the array that decides nothing.
         */
        $narrow = Role::findOrCreate('Filing Only', 'web');
        $narrow->syncPermissions([Permission::findOrCreate('documents.read', 'web')]);

        $filingOnly = User::factory()->create();
        $filingOnly->syncRoles([$narrow]);

        $this->actingAs($filingOnly)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('can.readDocuments', true)
                ->where('can.fileDocument', false)
                ->where('can.readFiles', false));

        $this->actingAs(User::factory()->create())
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->where('can.readDocuments', true)
                ->where('can.fileDocument', true)
                ->where('can.readFiles', true));
    }

    public function test_the_storage_figure_states_what_the_trash_is_still_holding(): void
    {
        $user = User::factory()->create();

        $live = $this->fileFor($user, 1_000);
        $trashed = $this->fileFor($user, 4_000);
        $trashed->delete();

        /*
         * `storage_bytes` reads through the soft-delete scope, so it is live
         * storage — and the trashed bytes are still on disk until files:purge
         * unlinks them. Reported apart rather than summed: one figure quietly
         * covering both is how "1 KB used" beside a trash holding 4 KB reads
         * as the whole answer.
         */
        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stats.storage_bytes', 1_000)
                ->where('stats.trashed_bytes', 4_000)
                ->where('stats.files', 1)
                ->where('stats.trashed', 1));

        $this->assertTrue($live->exists);
    }

    public function test_every_storage_kind_carries_a_chart_slot(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertInertia(function ($page) {
                // The ring is drawn in slot order and its palette was
                // validated on *those* adjacent pairs, so a kind arriving
                // without a slot would be drawn in no colour at all.
                foreach ($page->toArray()['props']['kinds'] as $kind) {
                    $this->assertArrayHasKey('slot', $kind);
                    $this->assertGreaterThanOrEqual(1, $kind['slot']);
                    $this->assertLessThanOrEqual(6, $kind['slot']);
                }
            });
    }

    public function test_the_tiles_carry_the_storage_and_queue_figures(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page->has('stats.storage_bytes')
                ->has('stats.files')
                ->has('stats.pending_requests')
                ->has('stats.links')
                ->has('stats.trashed')
                ->has('stats.downloads')
                ->has('stats.tagged')
                ->has('types')
                ->has('kinds')
                ->has('readers')
                ->has('awaiting'));
    }
}
