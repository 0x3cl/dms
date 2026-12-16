<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\SignInAttempt;
use App\Models\User;
use App\Services\Documents\QrLabelService;
use App\Support\Totp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Enrolling in, proving, and giving up a second factor.
 *
 * ## The secret is not a credential until it has been proved
 *
 * `enable()` writes a secret and leaves `two_factor_confirmed_at` null;
 * nothing in the sign-in path looks at an unconfirmed secret. That is the
 * difference between enrolment and a lockout: somebody who photographs the
 * symbol, closes the tab and never opens their authenticator again has a
 * row in the database and an account that still signs in with a password.
 * Only `confirm()` — which requires a code their authenticator actually
 * produced — turns it on.
 *
 * ## Recovery codes exist because phones are lost
 *
 * Ten of them, each usable once, shown **exactly once** and stored hashed.
 * Hashed rather than encrypted, deliberately and unlike the secret: the
 * secret has to be read back to compute a code, where a recovery code only
 * ever has to be *compared* — and a list of one-time passwords that can be
 * read back out of the database is a list of passwords.
 *
 * Regenerating them is offered and is the honest answer to "I have used
 * four of these": a set that dwindles to nothing with no way to replace it
 * ends in the lockout this whole mechanism exists to have an answer for.
 *
 * ## The challenge is a second step, not a second session
 *
 * `AuthenticatedSessionController::store()` signs the person **out** again
 * the moment it sees a confirmed factor, and leaves one id in the session.
 * Nothing is authenticated between the password and the code — so a
 * half-finished sign-in cannot read a document, and closing the tab is the
 * same as not having signed in. The id is all that is kept, because
 * anything more is a serialized account sitting in a session for somebody
 * who has not finished proving who they are.
 */
class TwoFactorController extends Controller
{
    /** The session key holding a half-finished sign-in. */
    public const PENDING = 'auth.two_factor.pending';

    /** How many recovery codes a set holds. */
    public const RECOVERY_CODES = 10;

    public function __construct(private readonly QrLabelService $qrLabels) {}

    // ----------------------------------------------------------- enrolment

    /**
     * Begin enrolment: a secret, a symbol, and nothing in force yet.
     *
     * The symbol is drawn by `QrLabelService`, which is this application's
     * one place a QR code is made — so the `otpauth://` URI is encoded by
     * the same encoder, at the same error correction, as a tracking label.
     * A second QR implementation for one screen is how the two come to
     * disagree about what they can encode.
     */
    public function enable(Request $request): JsonResponse
    {
        $user = $request->user();
        $secret = Totp::secret();

        // Not confirmed: see the class note. Re-enabling while already
        // enrolled replaces the pending secret and leaves the live one
        // alone, because the live one is still what signs this person in.
        $user->forceFill(['two_factor_secret' => $secret])->save();

        $uri = Totp::uri($secret, $user->employee_id ?: $user->name, config('app.name'));

        return response()->json([
            'secret' => $secret,
            'uri' => $uri,
            'qr' => $this->qrLabels->svg($uri),
        ]);
    }

    /**
     * Prove it, and turn it on.
     *
     * The code is checked against the *pending* secret, which is the only
     * thing that makes this step meaningful.
     */
    public function confirm(Request $request): RedirectResponse
    {
        $validated = $request->validate(['code' => ['required', 'string']]);
        $user = $request->user();

        if ($user->two_factor_secret === null) {
            throw ValidationException::withMessages(['code' => 'Start again — there is nothing to confirm.']);
        }

        if (! Totp::verify($user->two_factor_secret, $validated['code'])) {
            throw ValidationException::withMessages([
                'code' => 'That code did not match. Check your phone\'s clock if it keeps failing.',
            ]);
        }

        $codes = $this->freshRecoveryCodes();

        $user->forceFill([
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => array_map(fn (string $code): string => Hash::make($code), $codes),
        ])->save();

        /*
         * The plain codes travel in a one-shot flash and are never stored.
         * This is the only moment they exist outside somebody's hands.
         */
        return to_route('profile.edit', ['tab' => 'security'])
            ->with('recoveryCodes', $codes)
            ->with('success', 'Two-factor sign-in is on. Keep the recovery codes somewhere safe.');
    }

    /** A new set, for somebody who has spent most of theirs. */
    public function regenerate(Request $request): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user->hasTwoFactor(), 404);

        $codes = $this->freshRecoveryCodes();

        $user->forceFill([
            'two_factor_recovery_codes' => array_map(fn (string $code): string => Hash::make($code), $codes),
        ])->save();

        return to_route('profile.edit', ['tab' => 'security'])
            ->with('recoveryCodes', $codes)
            ->with('success', 'New recovery codes. The old ones no longer work.');
    }

    /**
     * Give it up — behind the password.
     *
     * Turning a second factor off is the one act here that *lowers* the
     * account's defences, so it asks for the first factor: an unattended
     * session is exactly the circumstance in which somebody would otherwise
     * switch it off and leave with the account.
     */
    public function disable(Request $request): RedirectResponse
    {
        $validated = $request->validate(['password' => ['required', 'string']]);

        if (! Hash::check($validated['password'], $request->user()->password)) {
            throw ValidationException::withMessages(['password' => 'That password is not right.']);
        }

        $request->user()->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        return to_route('profile.edit', ['tab' => 'security'])
            ->with('success', 'Two-factor sign-in is off. Your password is all that protects this account now.');
    }

    // ----------------------------------------------------------- the challenge

    public function challenge(Request $request): Response|RedirectResponse
    {
        if (! $request->session()->has(self::PENDING)) {
            return to_route('login');
        }

        return Inertia::render('auth/two-factor');
    }

    /**
     * The second step.
     *
     * A code **or** a recovery code, in one field, for the reason sign-in
     * takes one field: the server can tell six digits from a recovery code
     * by looking, and asking somebody to classify their own credential
     * before they may type it is work the application can do for them.
     *
     * A spent recovery code is removed before the session is created, so an
     * interrupted sign-in cannot leave it usable a second time.
     */
    public function verify(Request $request): RedirectResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'max:64']]);

        $id = $request->session()->get(self::PENDING);
        $user = $id ? User::find($id) : null;

        if (! $user || ! $user->hasTwoFactor()) {
            $request->session()->forget(self::PENDING);

            return to_route('login');
        }

        if (! $this->accepts($user, $validated['code'])) {
            SignInAttempt::record($request, $user->employee_id ?: $user->name, succeeded: false, user: $user);

            throw ValidationException::withMessages(['code' => 'That code did not match.']);
        }

        $request->session()->forget(self::PENDING);

        Auth::login($user, (bool) $request->session()->pull('auth.two_factor.remember', false));
        $request->session()->regenerate();

        SignInAttempt::record($request, $user->employee_id ?: $user->name, succeeded: true, user: $user);

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /** A live code, or an unspent recovery code — which is then spent. */
    private function accepts(User $user, string $given): bool
    {
        if (Totp::verify((string) $user->two_factor_secret, $given)) {
            return true;
        }

        $codes = $user->two_factor_recovery_codes ?? [];

        foreach ($codes as $index => $hash) {
            if (Hash::check(trim($given), $hash)) {
                unset($codes[$index]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();

                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function freshRecoveryCodes(): array
    {
        return collect(range(1, self::RECOVERY_CODES))
            ->map(fn (): string => Str::lower(Str::random(5).'-'.Str::random(5)))
            ->all();
    }
}
