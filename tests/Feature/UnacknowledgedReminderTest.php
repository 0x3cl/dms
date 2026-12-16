<?php

namespace Tests\Feature;

use App\Enums\DocumentAction;
use App\Models\Document;
use App\Models\DocumentLog;
use App\Models\User;
use App\Notifications\DocumentsAwaitingYou;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Chasing what nobody else can clear.
 *
 * The rules under test are all refusals. A reminder that arrives on the day
 * the document does is noise; one that arrives every week until somebody
 * gives in teaches them to file this application's mail unread, which costs
 * the office the only channel that reaches a person who is not in the app;
 * and one notification per document would do the same thing in a single
 * morning to anybody back from leave.
 */
class UnacknowledgedReminderTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Roles::STAFF);

        return $user;
    }

    /** A document tagged on somebody, as of `$daysAgo`. */
    private function tagged(User $owner, User $reader, int $daysAgo = 10): Document
    {
        $document = Document::factory()->create([
            'user_id' => $owner->id,
            'uploader_name' => $owner->name,
            'visibility' => 'private',
        ]);

        $document->allRecipients()->attach($reader->id);

        DB::table('document_recipients')
            ->where('document_id', $document->id)
            ->where('user_id', $reader->id)
            ->update(['created_at' => now()->subDays($daysAgo), 'updated_at' => now()->subDays($daysAgo)]);

        return $document;
    }

    public function test_an_unacknowledged_document_is_chased(): void
    {
        Notification::fake();

        $reader = $this->staff();
        $this->tagged($this->staff(), $reader);

        $this->artisan('documents:remind --apply')->assertSuccessful();

        Notification::assertSentTo($reader, DocumentsAwaitingYou::class);
    }

    public function test_an_acknowledged_document_is_not(): void
    {
        Notification::fake();

        $owner = $this->staff();
        $reader = $this->staff();
        $document = $this->tagged($owner, $reader);

        DocumentLog::record($document, DocumentAction::Received, $reader);

        $this->artisan('documents:remind --apply')->assertSuccessful();

        Notification::assertNothingSent();
    }

    /** A reminder must not overtake the notification it is reminding about. */
    public function test_a_document_tagged_today_is_left_alone(): void
    {
        Notification::fake();

        $reader = $this->staff();
        $this->tagged($this->staff(), $reader, daysAgo: 0);

        $this->artisan('documents:remind --apply --days=3')->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_a_revoked_viewer_is_not_chased(): void
    {
        Notification::fake();

        $owner = $this->staff();
        $reader = $this->staff();
        $document = $this->tagged($owner, $reader);

        DB::table('document_recipients')
            ->where('document_id', $document->id)
            ->update(['revoked_at' => now()]);

        $this->artisan('documents:remind --apply')->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_a_withdrawn_document_is_not_chased(): void
    {
        Notification::fake();

        $owner = $this->staff();
        $reader = $this->staff();
        $this->tagged($owner, $reader)->delete();

        $this->artisan('documents:remind --apply')->assertSuccessful();

        Notification::assertNothingSent();
    }

    /**
     * The window applies to the chasing as well as to the tagging. Without
     * this, a document somebody has not got to yet arrives every Monday.
     */
    public function test_nobody_is_chased_twice_inside_the_window(): void
    {
        Notification::fake();

        $reader = $this->staff();
        $this->tagged($this->staff(), $reader);

        $this->artisan('documents:remind --apply')->assertSuccessful();
        $this->artisan('documents:remind --apply')->assertSuccessful();

        Notification::assertSentToTimes($reader, DocumentsAwaitingYou::class, 1);
    }

    /** Eleven documents is one notification, not eleven. */
    public function test_a_person_gets_one_notification_for_the_batch(): void
    {
        Notification::fake();

        $owner = $this->staff();
        $reader = $this->staff();

        foreach (range(1, 3) as $ignored) {
            $this->tagged($owner, $reader);
        }

        $this->artisan('documents:remind --apply')->assertSuccessful();

        Notification::assertSentToTimes($reader, DocumentsAwaitingYou::class, 1);
    }

    /** Nothing reaches anybody without --apply, and nothing is stamped either. */
    public function test_a_dry_run_sends_nothing_and_stamps_nothing(): void
    {
        Notification::fake();

        $reader = $this->staff();
        $document = $this->tagged($this->staff(), $reader);

        $this->artisan('documents:remind')->assertSuccessful();

        Notification::assertNothingSent();
        $this->assertNull(DB::table('document_recipients')
            ->where('document_id', $document->id)
            ->value('reminded_at'));
    }
}
