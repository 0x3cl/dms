<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Acting on several documents at once.
 *
 * A batch endpoint is the easiest place in an application to lose a rule,
 * because the single-subject route it imitates is usually the one carrying
 * them. So what these tests pin is that the batch is **narrower or equal**,
 * never wider: the same server-issued confirmation, the same ownership rule
 * per row, and the same pairing of a document with its file.
 */
class DocumentBatchTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Roles::STAFF);

        return $user;
    }

    private function document(User $owner, string $title = 'Memo'): Document
    {
        return Document::factory()->create([
            'user_id' => $owner->id,
            'uploader_name' => $owner->name,
            'title' => $title,
            'visibility' => 'private',
        ]);
    }

    private function code(): string
    {
        return $this->postJson('/files/confirm-code', ['purpose' => 'withdraw'])->json('code');
    }

    // ------------------------------------------------------- bulk withdraw

    public function test_a_batch_is_withdrawn_on_one_confirmation(): void
    {
        $user = $this->staff();
        $first = $this->document($user, 'One');
        $second = $this->document($user, 'Two');

        $this->actingAs($user);

        $this->post('/documents/bulk-withdraw', [
            'codes' => [$first->code, $second->code],
            'confirmation' => $this->code(),
        ])->assertRedirect();

        $this->assertSoftDeleted('documents', ['id' => $first->id]);
        $this->assertSoftDeleted('documents', ['id' => $second->id]);
    }

    /** The gate the single route carries, carried here. */
    public function test_a_wrong_confirmation_withdraws_nothing(): void
    {
        $user = $this->staff();
        $document = $this->document($user);

        $this->actingAs($user)->post('/documents/bulk-withdraw', [
            'codes' => [$document->code],
            'confirmation' => '0000',
        ])->assertSessionHasErrors();

        $this->assertNotSoftDeleted('documents', ['id' => $document->id]);
    }

    public function test_somebody_elses_document_in_the_batch_is_left_alone(): void
    {
        $owner = $this->staff();
        $theirs = $this->document($owner, 'Theirs');

        $user = $this->staff();
        $mine = $this->document($user, 'Mine');

        $this->actingAs($user);

        $this->post('/documents/bulk-withdraw', [
            'codes' => [$mine->code, $theirs->code],
            'confirmation' => $this->code(),
        ])->assertRedirect();

        $this->assertSoftDeleted('documents', ['id' => $mine->id]);
        $this->assertNotSoftDeleted('documents', ['id' => $theirs->id]);
    }

    public function test_a_withdrawn_batch_can_be_restored_one_at_a_time(): void
    {
        $user = $this->staff();
        $document = $this->document($user);

        $this->actingAs($user);

        $this->post('/documents/bulk-withdraw', [
            'codes' => [$document->code],
            'confirmation' => $this->code(),
        ])->assertRedirect();

        $this->post('/documents/'.$document->id.'/restore')->assertRedirect();

        $this->assertNotSoftDeleted('documents', ['id' => $document->id]);
    }

    // ------------------------------------------------------------ bulk tag

    public function test_a_batch_is_tagged_with_one_request(): void
    {
        $user = $this->staff();
        $reader = $this->staff();
        $first = $this->document($user, 'One');
        $second = $this->document($user, 'Two');

        $this->actingAs($user)->post('/documents/bulk-tag', [
            'codes' => [$first->code, $second->code],
            'recipients' => [$reader->id],
        ])->assertRedirect();

        $this->assertTrue($first->fresh()->recipients->contains($reader->id));
        $this->assertTrue($second->fresh()->recipients->contains($reader->id));
    }

    public function test_tagging_does_not_reach_somebody_elses_document(): void
    {
        $owner = $this->staff();
        $theirs = $this->document($owner, 'Theirs');
        $reader = $this->staff();

        $this->actingAs($this->staff())->post('/documents/bulk-tag', [
            'codes' => [$theirs->code],
            'recipients' => [$reader->id],
        ])->assertRedirect();

        $this->assertFalse($theirs->fresh()->recipients->contains($reader->id));
    }

    /** Tagging the same person twice is a no-op, not a second row. */
    public function test_tagging_is_idempotent(): void
    {
        $user = $this->staff();
        $reader = $this->staff();
        $document = $this->document($user);

        foreach ([1, 2] as $ignored) {
            $this->actingAs($user)->post('/documents/bulk-tag', [
                'codes' => [$document->code],
                'recipients' => [$reader->id],
            ])->assertRedirect();
        }

        $this->assertSame(1, $document->fresh()->recipients()->count());
    }

    // -------------------------------------------------------- label sheet

    public function test_the_label_sheet_draws_the_batch(): void
    {
        $user = $this->staff();
        $first = $this->document($user, 'One');
        $second = $this->document($user, 'Two');

        $this->actingAs($user)
            ->get('/documents/labels?codes='.$first->code.','.$second->code)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('documents/labels', false)
                ->has('labels', 2)
                ->where('skipped', 0));
    }

    /**
     * A label encodes a public document's **share link**, so drawing one for
     * anybody who can name a code would be a quieter way to obtain a link its
     * uploader never sent. Dropped silently rather than refused, so this page
     * cannot be used to ask whether a code exists.
     */
    public function test_a_code_that_is_not_yours_is_dropped_and_counted(): void
    {
        $owner = $this->staff();
        $theirs = $this->document($owner, 'Theirs');

        $user = $this->staff();
        $mine = $this->document($user, 'Mine');

        $this->actingAs($user)
            ->get('/documents/labels?codes='.$mine->code.','.$theirs->code)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('labels', 1)
                ->where('labels.0.code', $mine->code)
                ->where('skipped', 1));
    }

    public function test_an_empty_batch_is_sent_back_to_the_register(): void
    {
        $this->actingAs($this->staff())
            ->get('/documents/labels')
            ->assertRedirect(route('documents.index'));
    }

    public function test_every_label_carries_a_drawn_symbol(): void
    {
        $user = $this->staff();
        $document = $this->document($user);

        $props = $this->actingAs($user)
            ->get('/documents/labels?codes='.$document->code)
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertStringContainsString('<svg', $props['labels'][0]['svg']);
    }
}
