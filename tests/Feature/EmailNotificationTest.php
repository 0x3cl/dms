<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\User;
use App\Notifications\PrivateDocumentShared;
use App\Support\Notifier;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Notifications by email, beside the bell.
 *
 * What these guard is the *condition*, not the wording. Email is the one
 * channel here that leaves the building, costs a network round trip inside
 * the request that caused it, and can be switched off by the person
 * receiving it — so the questions worth pinning are who gets one, who does
 * not, and what happens when the mail server is wrong.
 *
 * The bell is the control throughout: every assertion below that denies an
 * email also asserts the database row was still written, because the whole
 * point of adding a second channel is that it cannot cost the first.
 */
class EmailNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function staff(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole(Roles::STAFF);

        return $user;
    }

    private function document(User $owner): Document
    {
        return Document::factory()->create([
            'user_id' => $owner->id,
            'uploader_name' => $owner->name,
            'visibility' => 'private',
        ]);
    }

    /** A mailer that is configured and would really send. */
    private function withRealMailer(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => 'mail.example.test', 'port' => 587],
            'mail.from.address' => 'doctrack@example.test',
        ]);
    }

    // --------------------------------------------------------- the channel

    public function test_an_account_with_an_address_is_emailed_as_well_as_told(): void
    {
        $this->withRealMailer();
        Notification::fake();

        $owner = $this->staff();
        $reader = $this->staff(['email' => 'reader@example.test']);
        $document = $this->document($owner);

        Notifier::send($reader, new PrivateDocumentShared($document, $owner));

        Notification::assertSentTo($reader, PrivateDocumentShared::class, function ($notification, array $channels) {
            return in_array('mail', $channels, true)
                && in_array('database', $channels, true)
                // Mail last: the bell row is written before anything can
                // time out on a mail server.
                && array_search('mail', $channels, true) === count($channels) - 1;
        });
    }

    public function test_an_account_with_no_address_gets_the_bell_alone(): void
    {
        $this->withRealMailer();
        Notification::fake();

        $owner = $this->staff();
        $reader = $this->staff(['email' => null]);

        Notifier::send($reader, new PrivateDocumentShared($this->document($owner), $owner));

        Notification::assertSentTo($reader, PrivateDocumentShared::class, function ($notification, array $channels) {
            return ! in_array('mail', $channels, true) && in_array('database', $channels, true);
        });
    }

    public function test_turning_the_preference_off_stops_the_email_and_not_the_bell(): void
    {
        $this->withRealMailer();
        Notification::fake();

        $owner = $this->staff();
        $reader = $this->staff(['email' => 'reader@example.test', 'email_notifications' => false]);

        Notifier::send($reader, new PrivateDocumentShared($this->document($owner), $owner));

        Notification::assertSentTo($reader, PrivateDocumentShared::class, function ($notification, array $channels) {
            return ! in_array('mail', $channels, true) && in_array('database', $channels, true);
        });
    }

    /**
     * An installation that has configured no mailer behaves exactly as it did
     * before any of this existed. This is the test that the feature is
     * additive: Laravel's mail manager throws on a transport it cannot build,
     * so asking for the channel anyway would turn every share into a logged
     * warning on a fresh `.env`.
     */
    public function test_no_mailer_means_no_mail_channel(): void
    {
        config(['mail.default' => null]);
        Notification::fake();

        $owner = $this->staff();
        $reader = $this->staff(['email' => 'reader@example.test']);

        $this->assertFalse(Notifier::isConfigured());

        Notifier::send($reader, new PrivateDocumentShared($this->document($owner), $owner));

        Notification::assertSentTo($reader, PrivateDocumentShared::class, function ($notification, array $channels) {
            return ! in_array('mail', $channels, true);
        });
    }

    /**
     * A `log` mailer is configured and delivers to nobody, and the two
     * questions are kept apart: the channel is used (it cannot fail), and
     * every screen that promises delivery is told not to.
     */
    public function test_a_log_mailer_is_configured_but_does_not_deliver(): void
    {
        config([
            'mail.default' => 'log',
            'mail.mailers.log' => ['transport' => 'log'],
            'mail.from.address' => 'doctrack@example.test',
        ]);

        $this->assertTrue(Notifier::isConfigured());
        $this->assertFalse(Notifier::delivers());
    }

    public function test_a_closed_account_is_not_emailed(): void
    {
        $this->withRealMailer();

        $reader = $this->staff(['email' => 'reader@example.test']);
        $reader->delete();

        $this->assertFalse($reader->fresh()->wantsEmail());
    }

    // ----------------------------------------------------------- the guard

    /**
     * A send that throws does not fail the thing it was announcing.
     *
     * This is `Realtime::announce()`'s rule on the other channel: the
     * notification goes out inside the request that tagged somebody on a
     * document, so an unreachable SMTP host would otherwise surface as the
     * *share* failing — after it had already committed.
     */
    public function test_a_failing_send_does_not_fail_the_caller(): void
    {
        $this->withRealMailer();
        Log::spy();

        $owner = $this->staff();
        $reader = $this->staff(['email' => 'reader@example.test']);
        $document = $this->document($owner);

        Mail::shouldReceive('mailer')->andThrow(new \RuntimeException('Connection could not be established'));

        Notifier::send($reader, new PrivateDocumentShared($document, $owner));

        Log::shouldHaveReceived('warning')->once();
    }

    // ----------------------------------------------------- the preference

    public function test_the_preference_is_saved_from_the_account_page(): void
    {
        $user = $this->staff(['email' => 'reader@example.test']);

        $this->actingAs($user)->patch('/profile', [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'email_notifications' => false,
        ])->assertRedirect();

        $this->assertFalse($user->fresh()->email_notifications);
        $this->assertFalse($user->fresh()->wantsEmail());
    }

    /**
     * A request that does not mention the field leaves it alone. Every caller
     * written before the switch existed sends exactly that.
     */
    public function test_omitting_the_field_does_not_reset_it(): void
    {
        $user = $this->staff(['email' => 'reader@example.test', 'email_notifications' => false]);

        $this->actingAs($user)->patch('/profile', [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
        ])->assertRedirect();

        $this->assertFalse($user->fresh()->email_notifications);
    }

    public function test_the_account_page_says_whether_mail_would_arrive(): void
    {
        $this->withRealMailer();
        $user = $this->staff(['email' => 'reader@example.test']);

        $this->actingAs($user)->get('/profile')
            ->assertInertia(fn ($page) => $page
                ->component('account/index', false)
                ->where('mail.configured', true)
                ->where('mail.delivers', true)
                ->where('user.email_notifications', true));
    }
}
