<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\File;
use App\Models\User;
use App\Services\Files\FolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Withdrawing a document, and the way back.
 *
 * `documents` has been soft-deleted from the start, so a withdrawn document
 * was always still in the table — it simply appeared on no screen and had no
 * restore, which made Delete a one-way door whose only undo was a
 * hand-written UPDATE. These tests are the contract for the other half: the
 * row is reachable on the register's Deleted tab, restoring it is the exact
 * inverse of deleting it, and nothing else about the document was altered in
 * between.
 */
class DocumentTrashTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        Storage::fake('public');
    }

    /** @return array{Document, User, User} document, uploader, tagged reader */
    private function scene(): array
    {
        $uploader = User::factory()->superadmin()->create();
        $tagged = User::factory()->create();

        $this->actingAs($uploader)->post('/documents', [
            'title' => 'Case File',
            'document_type_id' => DocumentType::query()->where('code', 'MEMO')->value('id'),
            'visibility' => 'private',
            'file' => UploadedFile::fake()->create('case.pdf', 16, 'application/pdf'),
            'recipients' => [$tagged->id],
        ])->assertSessionHasNoErrors();

        return [Document::query()->latest('id')->firstOrFail(), $uploader, $tagged];
    }

    private function props(User $user, string $query = '')
    {
        return $this->actingAs($user)->get('/documents'.$query)->assertOk()->viewData('page')['props'];
    }

    /**
     * Withdrawing is confirmed against a code the server issued.
     *
     * The act is reversible, which is normally the argument against a code —
     * but a withdrawal reaches people who are not on the screen: a printed
     * label stops opening and every reader it was shared with loses it,
     * silently. Asserted on the server rather than in the dialog, or the
     * control would be a label on a button that anything posting the request
     * directly walks past.
     */
    public function test_withdrawing_without_the_confirmation_code_is_refused(): void
    {
        [$document, $uploader] = $this->scene();

        $this->actingAs($uploader)
            ->delete("/documents/{$document->id}")
            ->assertSessionHasErrors('confirmation');

        $this->assertNotSoftDeleted('documents', ['id' => $document->id]);

        $this->actingAs($uploader)
            ->delete("/documents/{$document->id}", ['confirmation' => '0000'])
            ->assertSessionHasErrors('confirmation');

        $this->assertNotSoftDeleted('documents', ['id' => $document->id]);
    }

    /**
     * A code is spent on use, so one cannot be harvested and replayed against
     * a second document — the dialog has to be opened, and read, each time.
     */
    public function test_a_withdrawal_code_cannot_be_used_twice(): void
    {
        [$first, $uploader] = $this->scene();

        $this->actingAs($uploader)->post('/documents', [
            'title' => 'Second Case File',
            'document_type_id' => DocumentType::query()->where('code', 'MEMO')->value('id'),
            'visibility' => 'private',
            'file' => UploadedFile::fake()->create('second.pdf', 16, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $second = Document::query()->latest('id')->firstOrFail();

        $confirmation = $this->withdrawal();

        $this->delete("/documents/{$first->id}", $confirmation)->assertRedirect();
        $this->assertSoftDeleted('documents', ['id' => $first->id]);

        $this->delete("/documents/{$second->id}", $confirmation)->assertSessionHasErrors('confirmation');
        $this->assertNotSoftDeleted('documents', ['id' => $second->id]);
    }

    public function test_a_deleted_document_is_listed_on_the_deleted_tab_and_nowhere_else(): void
    {
        [$document, $uploader] = $this->scene();

        $this->actingAs($uploader)->delete("/documents/{$document->id}", $this->withdrawal())->assertRedirect();

        $this->assertSoftDeleted('documents', ['id' => $document->id]);

        $mine = $this->props($uploader, '?tab=mine');
        $this->assertSame([], collect($mine['documents']['data'])->pluck('id')->all());
        $this->assertSame(1, $mine['counts']['deleted']);

        $deleted = $this->props($uploader, '?tab=deleted');
        $this->assertSame([$document->id], collect($deleted['documents']['data'])->pluck('id')->all());
    }

    /**
     * The trash is the uploader's own, even for an administrator: restoring
     * mirrors deleting, and what somebody took off the register is a decision
     * rather than something the register goes on showing to everybody.
     */
    public function test_the_deleted_tab_does_not_show_somebody_elses_withdrawn_documents(): void
    {
        [$document, $uploader] = $this->scene();
        $other = User::factory()->superadmin()->create();

        $this->actingAs($uploader)->delete("/documents/{$document->id}", $this->withdrawal());

        $props = $this->props($other, '?tab=deleted');

        $this->assertSame([], collect($props['documents']['data'])->pluck('id')->all());
        $this->assertSame(0, $props['counts']['deleted']);
    }

    /**
     * Restoring is clearing `deleted_at` and nothing else — which is the
     * point of the delete having been soft. The code, the file, the tagging
     * and the trail were never altered, so the document comes back as the
     * same document rather than as a copy of one.
     */
    public function test_restoring_puts_the_document_back_exactly_as_it_was(): void
    {
        [$document, $uploader, $tagged] = $this->scene();
        $code = $document->code;
        $fileId = $document->file_id;
        $logs = $document->logs()->count();

        $this->actingAs($uploader)->delete("/documents/{$document->id}", $this->withdrawal());
        $this->actingAs($uploader)->post("/documents/{$document->id}/restore")
            ->assertSessionHasNoErrors();

        $restored = Document::query()->findOrFail($document->id);

        $this->assertNull($restored->deleted_at);
        $this->assertSame($code, $restored->code);
        $this->assertSame($fileId, $restored->file_id);
        $this->assertSame($logs, $restored->logs()->count(), 'a restore must not add to the trail');
        $this->assertTrue($restored->recipients->contains($tagged));

        // And it opens again for the person it was shared with.
        $this->assertSame(
            'documents/show',
            $this->actingAs($tagged)->get("/documents/view/{$code}")->viewData('page')['component'],
        );
    }

    public function test_only_the_uploader_may_restore(): void
    {
        [$document, $uploader, $tagged] = $this->scene();

        $this->actingAs($uploader)->delete("/documents/{$document->id}", $this->withdrawal());

        $this->actingAs($tagged)->post("/documents/{$document->id}/restore")
            ->assertRedirect(route('dashboard'));

        $this->assertSoftDeleted('documents', ['id' => $document->id]);
    }

    /**
     * The route binds `withTrashed()`. Without it the model binding applies
     * the global scope and the one route that exists to reach a withdrawn
     * document 404s on every one of them.
     */
    public function test_the_restore_route_can_resolve_a_trashed_document(): void
    {
        [$document, $uploader] = $this->scene();

        $this->actingAs($uploader)->delete("/documents/{$document->id}", $this->withdrawal());

        $this->actingAs($uploader)->post("/documents/{$document->id}/restore")
            ->assertRedirect()
            ->assertSessionHas('success');
    }

    /** A second restore is a no-op, because the usual way to send one is a double-click. */
    public function test_restoring_a_live_document_is_refused_without_changing_anything(): void
    {
        [$document, $uploader] = $this->scene();

        $this->actingAs($uploader)->post("/documents/{$document->id}/restore")
            ->assertSessionHas('error');

        $this->assertNull($document->fresh()->deleted_at);
    }

    /**
     * The tab is a filter on one screen, so an unknown or unreachable one
     * degrades to "Uploaded by me" rather than refusing the page — the same
     * rule the All tab follows.
     */
    public function test_an_unknown_tab_still_renders_the_register(): void
    {
        [, $uploader] = $this->scene();

        $this->assertSame('mine', $this->props($uploader, '?tab=nonsense')['filters']['tab']);
    }

    // ------------------------------------------------------- the Trash screen

    /**
     * The Trash is the screen named after the question, so everything
     * soft-deleted has to be on it — a withdrawn document included.
     */
    public function test_a_withdrawn_document_is_listed_in_the_trash(): void
    {
        [$document, $uploader] = $this->scene();

        $this->actingAs($uploader)->delete("/documents/{$document->id}", $this->withdrawal());

        $props = $this->actingAs($uploader)->get('/files/trash')->assertOk()->viewData('page')['props'];

        $this->assertSame([$document->id], collect($props['documents'])->pluck('id')->all());
        $this->assertSame($document->code, $props['documents'][0]['code']);
        // Per row, like every other permission this module ships: the grid
        // and the table read each row's own.
        $this->assertTrue($props['documents'][0]['can_restore']);
    }

    /** And it can be restored from there, through the documents module's own route. */
    public function test_a_withdrawn_document_can_be_restored_from_the_trash(): void
    {
        [$document, $uploader] = $this->scene();

        $this->actingAs($uploader)->delete("/documents/{$document->id}", $this->withdrawal());
        $this->actingAs($uploader)->post("/documents/{$document->id}/restore")->assertSessionHasNoErrors();

        $props = $this->actingAs($uploader)->get('/files/trash')->assertOk()->viewData('page')['props'];

        $this->assertSame([], $props['documents']);
    }

    /** Somebody else's withdrawals are not in your trash, as they are not on your tab. */
    public function test_the_trash_lists_only_your_own_withdrawn_documents(): void
    {
        [$document, $uploader] = $this->scene();
        $other = User::factory()->superadmin()->create();

        $this->actingAs($uploader)->delete("/documents/{$document->id}", $this->withdrawal());

        $props = $this->actingAs($other)->get('/files/trash')->assertOk()->viewData('page')['props'];

        $this->assertSame([], $props['documents']);
    }

    /**
     * A document has no folder — its *file* does, and withdrawing the
     * document did not delete that file. Listing one inside a deleted folder
     * would claim a containment that does not exist.
     */
    public function test_withdrawn_documents_are_not_listed_inside_a_deleted_folder(): void
    {
        [$document, $uploader] = $this->scene();

        $this->actingAs($uploader)->delete("/documents/{$document->id}", $this->withdrawal());

        // A folder of the person's own: a register upload lands at the top of
        // their storage now, so there is no folder to borrow.
        $folders = app(FolderService::class);
        $folder = $folders->create($uploader, $folders->rootFor($uploader), 'Memoranda');

        $this->actingAs($uploader)
            ->post('/files/delete', ['items' => [['kind' => 'folder', 'public_id' => $folder->public_id]]])
            ->assertSessionHasNoErrors();

        $props = $this->actingAs($uploader)
            ->get("/files/trash?folder={$folder->public_id}")
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame([], $props['documents']);
    }

    /**
     * The file goes to the trash with it, and has no row of its own.
     *
     * Withdrawing used to leave the file in My Files, which made the
     * withdrawal a withdrawal of the register entry alone — the bytes stayed
     * where anybody holding a share on them could still read them, and the
     * one person who had just decided otherwise had no reason to go looking.
     *
     * Both rows are soft-deleted by one act now, and the trash lists **one
     * row for it**: the document, with its file folded into it. Two cards for
     * one delete — the register entry and the bytes underneath it — reads as
     * two things deleted and two things to put back, and it is one.
     */
    public function test_withdrawing_a_document_trashes_its_file_with_it(): void
    {
        [$document, $uploader] = $this->scene();

        $this->actingAs($uploader)->delete("/documents/{$document->id}", $this->withdrawal());

        $this->assertSoftDeleted('files', ['id' => $document->file_id]);

        $props = $this->actingAs($uploader)->get('/files/trash')->assertOk()->viewData('page')['props'];

        $this->assertSame([], collect($props['files']['data'])->pluck('name')->all());
        $this->assertSame([$document->code], collect($props['documents'])->pluck('code')->all());

        // The row names the file folded into it and carries its type, so it
        // draws the icon of the thing that was actually deleted rather than a
        // glyph for bytes that are missing — they are not missing, they are
        // in the trash with this row.
        $this->assertSame('case.pdf', $props['documents'][0]['file_name']);
        $this->assertSame('application/pdf', $props['documents'][0]['file_mime']);

        // And it is out of My Files, which is the half that was missing.
        $mine = $this->actingAs($uploader)->get('/files')->assertOk()->viewData('page')['props'];
        $this->assertSame([], collect($mine['files']['data'])->pluck('name')->all());
    }

    /**
     * Restoring the document brings the file back with it, wherever the
     * restore was asked for.
     */
    public function test_restoring_a_withdrawn_document_brings_its_file_back(): void
    {
        [$document, $uploader] = $this->scene();

        $this->actingAs($uploader)->delete("/documents/{$document->id}", $this->withdrawal());
        $this->actingAs($uploader)->post("/documents/{$document->id}/restore")
            ->assertSessionHasNoErrors();

        $this->assertNotSoftDeleted('documents', ['id' => $document->id]);
        $this->assertNotSoftDeleted('files', ['id' => $document->file_id]);

        $mine = $this->actingAs($uploader)->get('/files')->assertOk()->viewData('page')['props'];
        $this->assertSame(['case.pdf'], collect($mine['files']['data'])->pluck('name')->all());
    }

    /**
     * And the other way round: deleting the file withdraws the document.
     *
     * This was the worse half of the two. The register went on listing the
     * document, its page opened, its tracking code resolved — and every byte
     * behind it answered 404, so a document that looked intact could not be
     * opened by anybody, including the people it had been shared with.
     */
    public function test_deleting_the_file_withdraws_its_document(): void
    {
        [$document, $uploader] = $this->scene();
        $file = File::query()->findOrFail($document->file_id);

        $this->actingAs($uploader)->post('/files/delete', [
            'items' => [['kind' => 'file', 'public_id' => $file->public_id]],
        ])->assertSessionHasNoErrors();

        $this->assertSoftDeleted('documents', ['id' => $document->id]);

        $props = $this->props($uploader, '?tab=mine');
        $this->assertSame([], collect($props['documents']['data'])->pluck('id')->all());
        $this->assertSame(1, $props['counts']['deleted']);

        // And restoring the file puts the document back on the register.
        $this->actingAs($uploader)->post('/files/restore', [
            'kind' => 'file',
            'public_id' => $file->public_id,
        ])->assertSessionHasNoErrors();

        $this->assertNotSoftDeleted('documents', ['id' => $document->id]);
        $this->assertSame(
            'documents/show',
            $this->actingAs($uploader)->get("/documents/view/{$document->code}")->viewData('page')['component'],
        );
    }

    /**
     * The trash's other answer: gone for good, from either screen.
     *
     * A withdrawn document offered only the way back, which made it the one
     * row in the trash that could never be emptied — and because its file is
     * withheld from the file list while the two are paired, there was no
     * other row to erase it through either. It is the same act the file trash
     * performs, behind the same server-issued code.
     */
    public function test_a_withdrawn_document_can_be_deleted_permanently_with_its_file(): void
    {
        [$document, $uploader] = $this->scene();
        $file = File::query()->findOrFail($document->file_id);
        $path = $file->storage_path;

        $this->actingAs($uploader)->delete("/documents/{$document->id}", $this->withdrawal());

        $code = $this->actingAs($uploader)
            ->postJson('/files/confirm-code', ['purpose' => 'purge'])
            ->json('code');

        $this->actingAs($uploader)
            ->post("/documents/{$document->id}/purge", ['confirmation' => $code])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('documents', ['id' => $document->id]);
        $this->assertDatabaseMissing('files', ['id' => $file->id]);
        Storage::disk('documents')->assertMissing($path);
        // And the row on the other side goes with it, rather than being left
        // in the trash pointing at bytes that no longer exist.

        // And the trash is empty on both screens.
        $props = $this->actingAs($uploader)->get('/files/trash')->assertOk()->viewData('page')['props'];
        $this->assertSame([], $props['documents']);
        $this->assertSame([], collect($props['files']['data'])->pluck('name')->all());
        $this->assertSame(0, $this->props($uploader, '?tab=mine')['counts']['deleted']);
    }

    /**
     * The code is asserted against the server, exactly as `/files/purge`
     * asserts it: the request underneath the dialog deletes on its own, so a
     * check the page performed would be a label on a button.
     */
    public function test_erasing_a_document_refuses_a_wrong_confirmation_code(): void
    {
        [$document, $uploader] = $this->scene();

        $this->actingAs($uploader)->delete("/documents/{$document->id}", $this->withdrawal());
        $this->actingAs($uploader)->postJson('/files/confirm-code', ['purpose' => 'purge']);

        $this->actingAs($uploader)
            ->post("/documents/{$document->id}/purge", ['confirmation' => '0000'])
            ->assertSessionHasErrors();

        $this->assertSoftDeleted('documents', ['id' => $document->id]);
    }

    /** Only out of the trash, exactly as a file purge is. */
    public function test_a_document_still_on_the_register_cannot_be_erased(): void
    {
        [$document, $uploader] = $this->scene();

        $code = $this->actingAs($uploader)
            ->postJson('/files/confirm-code', ['purpose' => 'purge'])
            ->json('code');

        $this->actingAs($uploader)
            ->post("/documents/{$document->id}/purge", ['confirmation' => $code])
            ->assertSessionHas('error');

        $this->assertDatabaseHas('documents', ['id' => $document->id, 'deleted_at' => null]);
    }

    /** And it is the uploader's, like every other answer to a withdrawal. */
    public function test_somebody_else_cannot_erase_a_withdrawn_document(): void
    {
        [$document, $uploader] = $this->scene();
        $stranger = User::factory()->superadmin()->create();

        $this->actingAs($uploader)->delete("/documents/{$document->id}", $this->withdrawal());

        $code = $this->actingAs($stranger)
            ->postJson('/files/confirm-code', ['purpose' => 'purge'])
            ->json('code');

        $this->actingAs($stranger)
            ->post("/documents/{$document->id}/purge", ['confirmation' => $code])
            ->assertRedirect();

        $this->assertSoftDeleted('documents', ['id' => $document->id]);
    }

    /**
     * And the same two answers reached through the file.
     *
     * The file row is withheld from the trash while the two are paired, but
     * the endpoint is still there and `files:purge` still reaches those bytes
     * — so erasing the file has to take the register entry with it, or the
     * trash is emptied into a register holding a document that can never open
     * again.
     */
    public function test_erasing_the_file_from_the_trash_erases_its_document(): void
    {
        [$document, $uploader] = $this->scene();
        $file = File::query()->findOrFail($document->file_id);

        $this->actingAs($uploader)->post('/files/delete', [
            'items' => [['kind' => 'file', 'public_id' => $file->public_id]],
        ])->assertSessionHasNoErrors();

        // One row for it, whichever half was deleted.
        $props = $this->actingAs($uploader)->get('/files/trash')->assertOk()->viewData('page')['props'];
        $this->assertSame([], collect($props['files']['data'])->pluck('name')->all());
        $this->assertSame([$document->code], collect($props['documents'])->pluck('code')->all());

        $code = $this->actingAs($uploader)
            ->postJson('/files/confirm-code', ['purpose' => 'purge'])
            ->json('code');

        $this->actingAs($uploader)->post('/files/purge', [
            'items' => [['kind' => 'file', 'public_id' => $file->public_id]],
            'confirmation' => $code,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('files', ['id' => $file->id]);
        $this->assertDatabaseMissing('documents', ['id' => $document->id]);
        $this->assertSame(0, $this->props($uploader, '?tab=mine')['counts']['deleted']);
    }

    /**
     * A restore brings back the delete that was asked for, and no other.
     *
     * The batch is what decides it. A document withdrawn on its own last
     * week, whose file is deleted and restored today, must stay withdrawn —
     * nobody asked for that one back, and comparing `deleted_at` to guess is
     * the kind of inference an audit trail must not make.
     */
    public function test_restoring_a_file_does_not_revive_an_unrelated_withdrawal(): void
    {
        [$first, $uploader] = $this->scene();

        $this->actingAs($uploader)->post('/documents', [
            'title' => 'Second File',
            'document_type_id' => DocumentType::query()->where('code', 'MEMO')->value('id'),
            'visibility' => 'public',
            'file' => UploadedFile::fake()->create('second.pdf', 16, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $second = Document::query()->latest('id')->firstOrFail();

        // The first withdrawn on its own; the second's file deleted after.
        $this->actingAs($uploader)->delete("/documents/{$first->id}", $this->withdrawal());

        $secondFile = File::query()->findOrFail($second->file_id);
        $this->actingAs($uploader)->post('/files/delete', [
            'items' => [['kind' => 'file', 'public_id' => $secondFile->public_id]],
        ])->assertSessionHasNoErrors();

        $this->actingAs($uploader)->post('/files/restore', [
            'kind' => 'file',
            'public_id' => $secondFile->public_id,
        ])->assertSessionHasNoErrors();

        $this->assertNotSoftDeleted('documents', ['id' => $second->id]);
        $this->assertSoftDeleted('documents', ['id' => $first->id]);
    }
}
