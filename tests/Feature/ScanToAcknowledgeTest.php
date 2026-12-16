<?php

namespace Tests\Feature;

use App\Enums\DocumentAction;
use App\Models\Document;
use App\Models\DocumentLog;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Acknowledging a document in one tap, from the label.
 *
 * The acknowledgement is the one fact in this application that only the
 * reader can assert — which is why `Received` is `postable()` and `Downloaded`
 * never will be — and it was three clicks deep behind Log action, on a screen
 * reached by pointing a camera at a folder.
 *
 * Nothing new is written here: the shortcut posts the same endpoint, through
 * the same enum, under the same validation. What these tests pin is that
 * **arriving records nothing** and that the prompt is driven by what actually
 * happened rather than by a flag the browser can set.
 */
class ScanToAcknowledgeTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Roles::STAFF);

        return $user;
    }

    private function document(User $owner): Document
    {
        return Document::factory()->create([
            'user_id' => $owner->id,
            'uploader_name' => $owner->name,
            'visibility' => 'public',
        ]);
    }

    public function test_a_scanned_lookup_offers_the_acknowledgement(): void
    {
        $user = $this->staff();
        $document = $this->document($user);

        $this->actingAs($user)
            ->get('/documents/track?code='.$document->code.'&method=scan')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('documents/show', false)->where('scanned', true));
    }

    public function test_a_typed_code_does_not(): void
    {
        $user = $this->staff();
        $document = $this->document($user);

        $this->actingAs($user)
            ->get('/documents/track?code='.$document->code.'&method=code')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('scanned', false));
    }

    /** A photograph of the label is the same claim as a camera scan. */
    public function test_an_uploaded_label_image_counts_as_a_scan(): void
    {
        $user = $this->staff();
        $document = $this->document($user);

        $this->actingAs($user)
            ->get('/documents/track?code='.$document->code.'&method=upload')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('scanned', true));
    }

    /**
     * The prompt is an offer. A trail that recorded a receipt because
     * somebody looked at a page would be asserting, on their behalf, the one
     * thing they alone may say.
     */
    public function test_arriving_by_scan_records_no_receipt(): void
    {
        $user = $this->staff();
        $document = $this->document($user);

        $this->actingAs($user)->get('/documents/track?code='.$document->code.'&method=scan')->assertOk();

        $this->assertSame(0, DocumentLog::query()
            ->where('document_id', $document->id)
            ->where('action', DocumentAction::Received->value)
            ->count());
    }

    public function test_the_tap_writes_the_same_row_the_dialog_writes(): void
    {
        $user = $this->staff();
        $document = $this->document($user);

        $this->actingAs($user)->post('/document/log', [
            'document_id' => $document->id,
            'action' => DocumentAction::Received->value,
            'remarks' => '',
        ])->assertRedirect();

        $row = DocumentLog::query()
            ->where('document_id', $document->id)
            ->where('action', DocumentAction::Received->value)
            ->firstOrFail();

        $this->assertSame($user->id, $row->actor_id);
        $this->assertSame($user->name, $row->actor_name);
    }

    /**
     * Nothing refuses a second one: a document reaches the same person as
     * paper on Monday and as a re-sent copy on Friday, and the trail must be
     * able to say so.
     */
    public function test_acknowledging_twice_writes_two_rows(): void
    {
        $user = $this->staff();
        $document = $this->document($user);

        foreach ([1, 2] as $ignored) {
            $this->actingAs($user)->post('/document/log', [
                'document_id' => $document->id,
                'action' => DocumentAction::Received->value,
            ])->assertRedirect();
        }

        $this->assertSame(2, DocumentLog::query()
            ->where('document_id', $document->id)
            ->where('action', DocumentAction::Received->value)
            ->count());
    }
}
