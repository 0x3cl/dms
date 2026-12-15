<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What happens when an idle session ends.
 *
 * `config/session.php` has always expired a quiet account — the framework
 * slides the expiry on every request and drops it when nothing comes. What was
 * missing was the answer: a GET was redirected to the login page, which Inertia
 * follows and then cannot use, so the open tab got *"All Inertia requests must
 * receive a valid Inertia response"* in a white modal; a POST got a bare 419.
 * Neither said the words "you were signed out", which is the only thing the
 * reader needed.
 */
class IdleSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_page_carries_when_the_session_goes_stale(): void
    {
        /*
         * The page counts down to this rather than watching the pointer. An
         * activity tracker is a second definition of "idle" and it disagrees
         * with the server's in both directions — the Backups screen polls
         * every five seconds while a run is moving, which slides the expiry
         * with nobody at the desk.
         */
        $this->actingAs(User::factory()->create())
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(function ($page) {
                $expiresAt = $page->toArray()['props']['auth']['expires_at'];

                $this->assertIsInt($expiresAt);

                // Milliseconds, and about one lifetime away.
                $expected = now()->addMinutes((int) config('session.lifetime'))->valueOf();

                $this->assertEqualsWithDelta($expected, $expiresAt, 5_000);
            });
    }

    public function test_a_signed_out_page_counts_nothing(): void
    {
        // Null rather than absent: there is no session to count down, and the
        // watcher reads that as "stop" rather than as a missing prop.
        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('auth.expires_at', null));
    }

    public function test_a_dead_session_sends_an_inertia_tab_to_the_login_page(): void
    {
        /*
         * 409 with X-Inertia-Location is how Inertia is told to leave the SPA
         * and do a real browser navigation, which is what signing in again
         * needs: a fresh document carrying a new CSRF token. A 302 to an HTML
         * page is the thing it cannot use.
         */
        $this->get('/dashboard', ['X-Inertia' => 'true'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', route('login', ['expired' => 1]));
    }

    public function test_a_plain_request_is_left_to_the_framework(): void
    {
        // Not an Inertia request, so the ordinary redirect stands: a 409 is an
        // instruction to a client that is not listening.
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_the_login_page_says_why_it_is_being_shown(): void
    {
        $this->get('/login?expired=1')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('expired', true));

        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('expired', false));
    }

    public function test_an_idle_sign_out_is_not_congratulated(): void
    {
        $user = User::factory()->create();

        /*
         * Two reports of one event in two tones is one too many, and the
         * success flash is the wrong one: it thanks the reader for something
         * they did not do. The idle case carries its reason in the URL and
         * says it on the page.
         */
        $this->actingAs($user)
            ->post('/logout', ['expired' => true])
            ->assertRedirect(route('login', ['expired' => 1]))
            ->assertSessionMissing('success');

        $this->assertGuest();

        $this->actingAs(User::factory()->create())
            ->post('/logout')
            ->assertRedirect(route('login'))
            ->assertSessionHas('success');
    }
}
