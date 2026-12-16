<?php

namespace Tests\Feature;

use App\Enums\ActivityAction;
use App\Enums\DocumentAction;
use App\Events\ActivityTrailUpdated;
use App\Events\DocumentTrailUpdated;
use App\Models\ActivityLog;
use App\Models\Document;
use App\Models\DocumentLog;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * What goes out over a websocket, and what must not.
 */
class BroadcastingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Announced from the one place a trail row is built.
     *
     * Dispatching from `DocumentLog::record()` rather than from each caller is
     * what makes it impossible to write a row without the page hearing about
     * it — the same reason that factory exists at all.
     */
    public function test_recording_a_trail_row_announces_it(): void
    {
        Event::fake([DocumentTrailUpdated::class]);

        $user = User::factory()->create();
        $document = Document::factory()->create(['user_id' => $user->id]);

        $log = DocumentLog::record($document, DocumentAction::Reviewed, $user);

        Event::assertDispatched(
            DocumentTrailUpdated::class,
            fn (DocumentTrailUpdated $event): bool => $event->documentId === $document->id
                && $event->logId === $log->id,
        );
    }

    /**
     * A websocket that is not there is not a failure of the thing recorded.
     *
     * Every live event here is `ShouldBroadcastNow`, so the dispatch happens
     * synchronously inside the writer — and with no Reverb running it throws a
     * `BroadcastException` out of the middle of whatever was being recorded.
     * That shipped as a broken preview: the first `/files/preview` for a file
     * wrote its `previewed` row, threw while announcing it, and 500d, so the
     * page said "no in-browser preview" until a reload — at which point
     * `recordOnce()`'s five-minute window suppressed the row, and therefore the
     * broadcast, and the preview appeared. Inside `FileManager` it is worse:
     * the throw rolls back a move or a restore that had already succeeded.
     *
     * So both halves are asserted at once — the row is written and nothing is
     * thrown — against a broadcaster that fails the way an absent daemon does.
     */
    public function test_a_failing_broadcast_does_not_fail_the_row_it_was_about(): void
    {
        $this->breakBroadcasting();

        $user = User::factory()->create();
        $document = Document::factory()->create(['user_id' => $user->id]);

        $activity = ActivityLog::record($user, ActivityAction::Uploaded);
        $trail = DocumentLog::record($document, DocumentAction::Reviewed, $user);

        $this->assertDatabaseHas('activity_logs', ['id' => $activity->id]);
        $this->assertDatabaseHas('document_logs', ['id' => $trail->id]);
    }

    /**
     * Point broadcasting at a connection that throws, as a down Reverb does.
     */
    private function breakBroadcasting(): void
    {
        Broadcast::extend('throwing', fn (): Broadcaster => new class implements Broadcaster
        {
            /** @param array<string, mixed> $payload */
            public function broadcast(array $channels, $event, array $payload = []): void
            {
                throw new BroadcastException('No connection to the websocket server.');
            }

            /** @return mixed */
            public function auth($request)
            {
                return null;
            }

            /** @return mixed */
            public function validAuthenticationResponse($request, $result)
            {
                return null;
            }
        });

        config([
            'broadcasting.default' => 'throwing',
            'broadcasting.connections.throwing' => ['driver' => 'throwing'],
        ]);
    }

    public function test_recording_an_activity_row_announces_it(): void
    {
        Event::fake([ActivityTrailUpdated::class]);

        $user = User::factory()->create();
        $row = ActivityLog::record($user, ActivityAction::Uploaded);

        Event::assertDispatched(
            ActivityTrailUpdated::class,
            fn (ActivityTrailUpdated $event): bool => $event->entryId === $row->id,
        );
    }

    /** A document's trail is announced only on that document's channel. */
    public function test_a_trail_event_names_only_its_own_document(): void
    {
        $user = User::factory()->create();
        $document = Document::factory()->create(['user_id' => $user->id]);
        $log = DocumentLog::record($document, DocumentAction::Reviewed, $user);

        $channels = array_map(
            fn ($channel): string => (string) $channel,
            DocumentTrailUpdated::from($log)->broadcastOn(),
        );

        $this->assertSame(["private-documents.{$document->id}"], $channels);
    }

    /**
     * A signal, not the row.
     *
     * The payload is two values the client needs only to decide whether to
     * refetch. Anything more would be a second serializer beside the
     * controller's, which is how a field nobody meant to expose gets exposed —
     * and an audit row must never carry a live credential.
     */
    public function test_the_payload_carries_no_record_and_no_credential(): void
    {
        $user = User::factory()->create();
        $document = Document::factory()->create(['user_id' => $user->id]);
        $log = DocumentLog::record($document, DocumentAction::Reviewed, $user, 'a private remark', '10.0.0.9');

        $payload = DocumentTrailUpdated::from($log)->broadcastWith();

        $this->assertSame(['id', 'occurred_at'], array_keys($payload));

        $flat = json_encode($payload);
        foreach (['token', 'signature', 'ip_address', '10.0.0.9', 'a private remark', 'actor_name'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, (string) $flat);
        }
    }

    /**
     * Broadcast now, not queued.
     *
     * With `ShouldBroadcast` and a database queue, nothing would reach a
     * browser until a worker ran — which on an installation without a
     * supervised `queue:work` is never. These payloads are two integers and
     * the write is already inside a request.
     */
    public function test_trail_events_broadcast_immediately(): void
    {
        $this->assertInstanceOf(ShouldBroadcastNow::class, new DocumentTrailUpdated(1, 1, 'now'));
        $this->assertInstanceOf(ShouldBroadcastNow::class, new ActivityTrailUpdated(1, 'now'));
    }

    /** Notifications reach the bell on the recipient's own channel. */
    public function test_a_user_is_notified_on_their_own_channel(): void
    {
        $user = User::factory()->create();

        $this->assertSame("users.{$user->id}", $user->receivesBroadcastNotificationsOn());
    }
}
