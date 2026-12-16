<?php

namespace Tests\Feature;

use App\Enums\DocumentAction;
use App\Enums\DocumentRelation as Kind;
use App\Models\Document;
use App\Models\DocumentLog;
use App\Models\DocumentRelation;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One document standing to another.
 *
 * The interesting property is not that a row is written but **what a reader
 * at each end is told**. A relation reaches across a boundary the rest of
 * this application spends its effort maintaining: the far document may be
 * one this reader has no claim on at all. So the rule is the refusal page's
 * — the tracking code, which is the handle somebody quotes to ask, and never
 * the title, which is the disclosure.
 */
class DocumentRelationTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Roles::STAFF);

        return $user;
    }

    private function document(User $owner, string $visibility = 'public', string $title = 'Memo'): Document
    {
        return Document::factory()->create([
            'user_id' => $owner->id,
            'uploader_name' => $owner->name,
            'visibility' => $visibility,
            'title' => $title,
        ]);
    }

    public function test_a_relation_is_stored_once_and_read_from_both_ends(): void
    {
        $user = $this->staff();
        $reply = $this->document($user, title: 'The reply');
        $original = $this->document($user, title: 'The original');

        $this->actingAs($user)->post('/documents/'.$reply->id.'/relations', [
            'code' => $original->code,
            'kind' => Kind::Replies->value,
        ])->assertRedirect();

        $this->assertSame(1, DocumentRelation::query()->count());

        // Read from the reply: "Replies to".
        $this->get('/documents/view/'.$reply->code)
            ->assertInertia(fn ($page) => $page
                ->has('relations', 1)
                ->where('relations.0.label', Kind::Replies->label())
                ->where('relations.0.code', $original->code));

        // Read from the original: the other sentence, same row.
        $this->get('/documents/view/'.$original->code)
            ->assertInertia(fn ($page) => $page
                ->has('relations', 1)
                ->where('relations.0.label', Kind::Replies->inverseLabel())
                ->where('relations.0.code', $reply->code));
    }

    public function test_both_documents_get_a_trail_entry(): void
    {
        $user = $this->staff();
        $one = $this->document($user);
        $two = $this->document($user);

        $this->actingAs($user)->post('/documents/'.$one->id.'/relations', [
            'code' => $two->code,
            'kind' => Kind::Supersedes->value,
        ])->assertRedirect();

        foreach ([$one, $two] as $document) {
            $this->assertSame(1, DocumentLog::query()
                ->where('document_id', $document->id)
                ->where('action', DocumentAction::Related->value)
                ->count());
        }
    }

    /** Relating the same pair the same way twice is a no-op, not a second row. */
    public function test_the_same_relation_is_not_made_twice(): void
    {
        $user = $this->staff();
        $one = $this->document($user);
        $two = $this->document($user);

        foreach ([1, 2] as $ignored) {
            $this->actingAs($user)->post('/documents/'.$one->id.'/relations', [
                'code' => $two->code,
                'kind' => Kind::Relates->value,
            ])->assertRedirect();
        }

        $this->assertSame(1, DocumentRelation::query()->count());

        // Two rows, not four: one relate writes one entry at each end.
        $this->assertSame(2, DocumentLog::query()->where('action', DocumentAction::Related->value)->count());
    }

    /** Two documents may be related twice in two different ways. */
    public function test_two_kinds_between_the_same_pair_are_allowed(): void
    {
        $user = $this->staff();
        $one = $this->document($user);
        $two = $this->document($user);

        foreach ([Kind::Attaches, Kind::Relates] as $kind) {
            $this->actingAs($user)->post('/documents/'.$one->id.'/relations', [
                'code' => $two->code,
                'kind' => $kind->value,
            ])->assertRedirect();
        }

        $this->assertSame(2, DocumentRelation::query()->count());
    }

    public function test_a_document_cannot_be_related_to_itself(): void
    {
        $user = $this->staff();
        $document = $this->document($user);

        $this->actingAs($user)->post('/documents/'.$document->id.'/relations', [
            'code' => $document->code,
            'kind' => Kind::Relates->value,
        ])->assertSessionHasErrors('code');

        $this->assertSame(0, DocumentRelation::query()->count());
    }

    /** Only the uploader may say what their document stands to. */
    public function test_somebody_else_cannot_relate_your_document(): void
    {
        $owner = $this->staff();
        $theirs = $this->document($owner);
        $other = $this->document($owner);

        $this->actingAs($this->staff())->post('/documents/'.$theirs->id.'/relations', [
            'code' => $other->code,
            'kind' => Kind::Relates->value,
        ])->assertNotFound();
    }

    /**
     * The far end needs only to be readable — otherwise a reply could be
     * filed only by whoever filed the memo it answers.
     */
    public function test_the_far_document_need_only_be_readable(): void
    {
        $theirs = $this->document($this->staff(), 'public', 'Their public memo');

        $user = $this->staff();
        $mine = $this->document($user, title: 'My reply');

        $this->actingAs($user)->post('/documents/'.$mine->id.'/relations', [
            'code' => $theirs->code,
            'kind' => Kind::Replies->value,
        ])->assertRedirect();

        $this->assertSame(1, DocumentRelation::query()->count());
    }

    /** An unreachable code and an unknown one must answer identically. */
    public function test_an_unreadable_far_document_answers_as_an_unknown_code(): void
    {
        $confidential = $this->document($this->staff(), 'confidential', 'Not for you');

        $user = $this->staff();
        $mine = $this->document($user);

        $unknown = $this->actingAs($user)->post('/documents/'.$mine->id.'/relations', [
            'code' => 'NOPE-20261216-0001',
            'kind' => Kind::Relates->value,
        ])->assertSessionHasErrors('code');

        $refused = $this->post('/documents/'.$mine->id.'/relations', [
            'code' => $confidential->code,
            'kind' => Kind::Relates->value,
        ])->assertSessionHasErrors('code');

        $this->assertSame(
            $unknown->getSession()->get('errors')->get('code'),
            $refused->getSession()->get('errors')->get('code'),
        );
    }

    /**
     * The disclosure line: a reader who may not open the far document is
     * told its code and the kind of relation, and nothing else.
     */
    public function test_a_reader_is_not_told_the_title_of_a_document_they_cannot_open(): void
    {
        $owner = $this->staff();
        $public = $this->document($owner, 'public', 'The open one');
        $secret = $this->document($owner, 'confidential', 'The secret one');

        $this->actingAs($owner)->post('/documents/'.$public->id.'/relations', [
            'code' => $secret->code,
            'kind' => Kind::Relates->value,
        ])->assertRedirect();

        $this->actingAs($this->staff())
            ->get('/documents/view/'.$public->code)
            ->assertInertia(fn ($page) => $page
                ->has('relations', 1)
                ->where('relations.0.code', $secret->code)
                ->where('relations.0.title', null)
                ->where('relations.0.readable', false));
    }

    public function test_a_superseded_document_says_so_at_the_top(): void
    {
        $user = $this->staff();
        $old = $this->document($user, title: 'March circular');
        $new = $this->document($user, title: 'April circular');

        $this->actingAs($user)->post('/documents/'.$new->id.'/relations', [
            'code' => $old->code,
            'kind' => Kind::Supersedes->value,
        ])->assertRedirect();

        $this->get('/documents/view/'.$old->code)
            ->assertInertia(fn ($page) => $page->where('supersededBy.code', $new->code));

        // And the newer one is not itself marked.
        $this->get('/documents/view/'.$new->code)
            ->assertInertia(fn ($page) => $page->where('supersededBy', null));
    }

    public function test_a_relation_can_be_removed_from_either_end(): void
    {
        $user = $this->staff();
        $one = $this->document($user);
        $two = $this->document($user);

        $this->actingAs($user)->post('/documents/'.$one->id.'/relations', [
            'code' => $two->code,
            'kind' => Kind::Relates->value,
        ]);

        $relation = DocumentRelation::query()->sole();

        // From the far end, which is where somebody taking down "superseded
        // by X" is usually standing.
        $this->delete('/documents/'.$two->id.'/relations/'.$relation->id)->assertRedirect();

        $this->assertSame(0, DocumentRelation::query()->count());
        $this->assertSame(2, DocumentLog::query()->where('action', DocumentAction::Unrelated->value)->count());
    }

    /** Deleting a document takes its relations with it: half a relation is false. */
    public function test_relations_go_when_a_document_is_erased(): void
    {
        $user = $this->staff();
        $one = $this->document($user);
        $two = $this->document($user);

        $this->actingAs($user)->post('/documents/'.$one->id.'/relations', [
            'code' => $two->code,
            'kind' => Kind::Relates->value,
        ]);

        $two->forceDelete();

        $this->assertSame(0, DocumentRelation::query()->count());
    }
}
