<?php

namespace Tests\Feature;

use App\Models\SignInAttempt;
use App\Models\User;
use App\Support\Roles;
use App\Support\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * What protects an account, and what it can be asked about itself.
 *
 * Three things are under test and each is a property rather than a feature.
 * A failed sign-in is recorded *and reveals nothing new* — the refusal is
 * identical whether or not the identifier exists. An unproved second factor
 * is not in force, because the alternative is locking somebody out of their
 * own account by closing a tab. And a recovery code works exactly once.
 */
class AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function staff(array $attributes = []): User
    {
        $user = User::factory()->create([...$attributes, 'password' => Hash::make('Correct-horse-9')]);
        $user->assignRole(Roles::STAFF);

        return $user;
    }

    // ------------------------------------------------------ sign-in history

    public function test_a_successful_sign_in_is_recorded(): void
    {
        $user = $this->staff();

        $this->post('/login', ['login' => $user->employee_id, 'password' => 'Correct-horse-9'])
            ->assertRedirect();

        $attempt = SignInAttempt::query()->sole();
        $this->assertTrue($attempt->succeeded);
        $this->assertSame($user->id, $attempt->user_id);
    }

    public function test_a_failed_sign_in_is_recorded_against_the_account_it_was_aimed_at(): void
    {
        $user = $this->staff();

        $this->post('/login', ['login' => $user->employee_id, 'password' => 'wrong'])
            ->assertSessionHasErrors('login');

        $attempt = SignInAttempt::query()->sole();
        $this->assertFalse($attempt->succeeded);
        $this->assertSame($user->id, $attempt->user_id);
    }

    /** The interesting row: somebody trying identifiers this office never issued. */
    public function test_a_failed_sign_in_on_an_unknown_identifier_is_recorded_with_no_account(): void
    {
        $this->post('/login', ['login' => 'nobody-here', 'password' => 'wrong'])
            ->assertSessionHasErrors('login');

        $attempt = SignInAttempt::query()->sole();
        $this->assertFalse($attempt->succeeded);
        $this->assertNull($attempt->user_id);
        $this->assertSame('nobody-here', $attempt->identifier);
    }

    /** Nothing derived from a password may be in an audit row. */
    public function test_no_password_material_is_stored(): void
    {
        $this->post('/login', ['login' => 'someone', 'password' => 'hunter2-is-secret']);

        $this->assertStringNotContainsString(
            'hunter2',
            json_encode(SignInAttempt::query()->sole()->toArray()),
        );
    }

    public function test_the_account_page_shows_only_your_own_attempts(): void
    {
        $mine = $this->staff();
        $theirs = $this->staff();

        SignInAttempt::query()->create([
            'user_id' => $theirs->id, 'identifier' => $theirs->employee_id,
            'succeeded' => true, 'occurred_at' => now(),
        ]);
        SignInAttempt::query()->create([
            'user_id' => $mine->id, 'identifier' => $mine->employee_id,
            'succeeded' => false, 'occurred_at' => now(),
        ]);

        $this->actingAs($mine)->get('/profile')
            ->assertInertia(fn ($page) => $page->component('account/index', false)->has('signIns', 1));
    }

    // --------------------------------------------------------- the password

    public function test_the_policy_refuses_a_short_password(): void
    {
        $user = $this->staff();

        $this->actingAs($user)->put('/password', [
            'current_password' => 'Correct-horse-9',
            'password' => 'short1A',
            'password_confirmation' => 'short1A',
            // The account page keeps this form's errors in their own bag so they
            // cannot collide with the profile form beside them.
        ])->assertSessionHasErrors('password', null, 'updatePassword');
    }

    public function test_the_policy_refuses_one_with_no_digit(): void
    {
        $user = $this->staff();

        $this->actingAs($user)->put('/password', [
            'current_password' => 'Correct-horse-9',
            'password' => 'NoDigitsHere',
            'password_confirmation' => 'NoDigitsHere',
        ])->assertSessionHasErrors('password', null, 'updatePassword');
    }

    public function test_the_policy_accepts_a_long_mixed_one(): void
    {
        $user = $this->staff();

        $this->actingAs($user)->put('/password', [
            'current_password' => 'Correct-horse-9',
            'password' => 'Staple-Battery-7',
            'password_confirmation' => 'Staple-Battery-7',
        ])->assertSessionHasNoErrors();
    }

    // ------------------------------------------------------- two factor

    public function test_enrolling_does_not_turn_it_on_until_it_is_proved(): void
    {
        $user = $this->staff();

        $this->actingAs($user)->post('/two-factor/enable')->assertOk();

        $user->refresh();
        $this->assertNotNull($user->two_factor_secret);
        $this->assertFalse($user->hasTwoFactor());

        // And the half-finished enrolment must not add a step to sign-in.
        $this->post('/login', ['login' => $user->employee_id, 'password' => 'Correct-horse-9'])
            ->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_a_proved_code_turns_it_on_and_hands_back_recovery_codes(): void
    {
        $user = $this->staff();

        $secret = $this->actingAs($user)->post('/two-factor/enable')->json('secret');

        $this->post('/two-factor/confirm', ['code' => Totp::at($secret, intdiv(time(), Totp::STEP))])
            ->assertRedirect()
            ->assertSessionHas('recoveryCodes');

        $this->assertTrue($user->fresh()->hasTwoFactor());
        $this->assertCount(10, $user->fresh()->two_factor_recovery_codes);
    }

    public function test_a_wrong_code_does_not_turn_it_on(): void
    {
        $user = $this->staff();
        $this->actingAs($user)->post('/two-factor/enable');

        $this->post('/two-factor/confirm', ['code' => '000000'])->assertSessionHasErrors('code');

        $this->assertFalse($user->fresh()->hasTwoFactor());
    }

    /** The whole point: the password stops being enough. */
    public function test_sign_in_stops_at_the_challenge_and_authenticates_nobody(): void
    {
        $user = $this->enrolled();

        $this->post('/login', ['login' => $user->employee_id, 'password' => 'Correct-horse-9'])
            ->assertRedirect(route('two-factor.challenge'));

        $this->assertGuest();
    }

    public function test_the_code_completes_the_sign_in(): void
    {
        $user = $this->enrolled();
        $secret = $user->fresh()->two_factor_secret;

        $this->post('/login', ['login' => $user->employee_id, 'password' => 'Correct-horse-9']);
        $this->post('/two-factor', ['code' => Totp::at($secret, intdiv(time(), Totp::STEP))])
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_wrong_code_does_not(): void
    {
        $user = $this->enrolled();

        $this->post('/login', ['login' => $user->employee_id, 'password' => 'Correct-horse-9']);
        $this->post('/two-factor', ['code' => '111111'])->assertSessionHasErrors('code');

        $this->assertGuest();
    }

    /** A recovery code is a one-time password and is spent on use. */
    public function test_a_recovery_code_works_once(): void
    {
        $codes = [];
        $user = $this->enrolled($codes);

        $this->post('/login', ['login' => $user->employee_id, 'password' => 'Correct-horse-9']);
        $this->post('/two-factor', ['code' => $codes[0]])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
        $this->assertCount(9, $user->fresh()->two_factor_recovery_codes);

        $this->post('/logout');
        $this->post('/login', ['login' => $user->employee_id, 'password' => 'Correct-horse-9']);
        $this->post('/two-factor', ['code' => $codes[0]])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_turning_it_off_needs_the_password(): void
    {
        $user = $this->enrolled();

        $this->actingAs($user)->delete('/two-factor', ['password' => 'wrong'])
            ->assertSessionHasErrors('password');
        $this->assertTrue($user->fresh()->hasTwoFactor());

        $this->delete('/two-factor', ['password' => 'Correct-horse-9'])->assertRedirect();
        $this->assertFalse($user->fresh()->hasTwoFactor());
    }

    /** The challenge is not a door of its own. */
    public function test_the_challenge_is_refused_with_no_pending_sign_in(): void
    {
        $this->get('/two-factor')->assertRedirect(route('login'));
    }

    /**
     * An enrolled account, with its recovery codes handed back by reference.
     *
     * They are read off the confirming response rather than out of the
     * session afterwards, because that is the only place they exist: the
     * stored ones are hashes, which is the whole arrangement.
     *
     * @param  list<string>  $codes
     */
    private function enrolled(array &$codes = []): User
    {
        $user = $this->staff();
        $secret = $this->actingAs($user)->post('/two-factor/enable')->json('secret');
        $codes = $this->post('/two-factor/confirm', ['code' => Totp::at($secret, intdiv(time(), Totp::STEP))])
            ->getSession()
            ->get('recoveryCodes', []);
        $this->post('/logout');

        return $user;
    }
}
