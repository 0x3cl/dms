<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(Request $request): Response
    {
        /*
         * One prop, and it is the answer to "why am I looking at this page".
         * An idle session ends behind an open tab and the reader did nothing
         * to cause it, so arriving at a sign-in form with no explanation reads
         * as the application having lost their work. It says what happened and
         * nothing about who they are: the parameter is in a URL that may be
         * bookmarked or shared.
         *
         * `canRegister` went with self-registration: there is no sign-up page
         * to offer, and a flag whose only value is `true` is a switch nothing
         * can turn.
         */
        return Inertia::render('auth/login', [
            'expired' => $request->boolean('expired'),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     *
     * Authentication goes through LoginRequest so the attempt is rate limited;
     * do not inline Auth::attempt() here again.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $user = Auth::user();

        /*
         * A confirmed second factor makes the password the *first* step and
         * not the whole of it, so the session created by `authenticate()` is
         * taken straight back off: nothing is authenticated between here and
         * the code, which is what stops a half-finished sign-in from reading
         * a document.
         *
         * Only the id is kept. Anything more is a serialized account sitting
         * in a session belonging to somebody who has not finished proving
         * who they are — and the id is all `verify()` needs, since it
         * re-reads the account anyway.
         *
         * An *unconfirmed* secret is deliberately not enough to reach this
         * branch; see TwoFactorController on why that is the difference
         * between enrolment and a lockout.
         */
        if ($user && $user->hasTwoFactor()) {
            Auth::guard('web')->logout();

            $request->session()->put(TwoFactorController::PENDING, $user->id);
            $request->session()->put('auth.two_factor.remember', $request->boolean('remember'));

            return to_route('two-factor.challenge');
        }

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     *
     * To the **sign-in page**, not the public landing page. Signing out is
     * something somebody does at the end of a shift at a shared desk, and the
     * next thing they or the next person needs is the form — the landing page
     * is a step away from it, and it reads as "you have been put outside"
     * rather than "you are signed out". It is also where every other way out
     * of a session already lands: an expired session and
     * `unauthorizedRedirect()` for a guest both go to `login`.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        /*
         * Signing out deliberately and being signed out for inactivity are the
         * same act and not the same message. The idle case carries its reason
         * in the URL and says it on the page itself — and carries *no* success
         * flash, because a green "you have been signed out" toast over an amber
         * "you were signed out because the session had been idle" is the same
         * event reported twice in two tones, the first of which congratulates
         * the reader on something they did not do.
         */
        if ($request->boolean('expired')) {
            return redirect()->route('login', ['expired' => 1]);
        }

        return redirect()->route('login')->with('success', 'You have been signed out.');
    }
}
