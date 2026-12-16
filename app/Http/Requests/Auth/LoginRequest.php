<?php

namespace App\Http\Requests\Auth;

use App\Models\SignInAttempt;
use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Signing in with **either** the employee ID or the email address.
 *
 * The employee ID is still the credential the office issues and the one
 * printed on a lanyard; email is the one people type without thinking, and it
 * was already on the account — nullable and unique — because the password
 * broker has nothing else to look an account up by. Accepting only the first
 * meant somebody who had just used their email to reset their password then
 * had to sign in with something else.
 *
 * One field, not two. A pair of boxes, or a toggle between them, asks the
 * person to classify their own identifier before they may type it, and the
 * form already knows: an identifier that is a valid email address is looked
 * up as an email, and everything else as an employee ID. There is exactly one
 * `Auth::attempt()` either way, because trying both in turn would hash the
 * password twice and make a wrong employee ID measurably slower to refuse
 * than a wrong email.
 *
 * This request is also what brings the rate limiting with it; the controller
 * must not call Auth::attempt() itself. It previously did, so there was no
 * throttling on sign-in at all.
 */
class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'login' => ['required', 'string'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * What the person typed, named as the thing it is rather than as one of
     * the two it might be.
     */
    public function attributes(): array
    {
        return ['login' => 'employee ID or email'];
    }

    /**
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        $credentials = $this->credentials();

        if (! Auth::attempt($credentials, $this->boolean('remember'))) {
            RateLimiter::hit($this->throttleKey());

            /*
             * The failure is recorded, and the account is resolved only to
             * attach the row to it.
             *
             * This is the one place in the sign-in path that looks an
             * identifier up without a password, and it is deliberately
             * *after* the refusal: the answer is already decided, so it
             * cannot change what the person is told and cannot become a
             * timing difference between an identifier that exists and one
             * that does not. A row with a null `user_id` is the interesting
             * one — somebody trying identifiers this office never issued.
             */
            SignInAttempt::record(
                $this,
                (string) $this->input('login'),
                succeeded: false,
                user: $this->accountFor($credentials),
            );

            throw ValidationException::withMessages([
                'login' => trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());

        SignInAttempt::record($this, (string) $this->input('login'), succeeded: true, user: Auth::user());
    }

    /**
     * Which column the identifier is looked up in.
     *
     * The test is the shape of the string, not a hint from the browser: a
     * `@` is what separates the two vocabularies, and an employee ID that is
     * also a valid email address is not a thing this office issues. The
     * refusal is identical either way — `auth.failed` names neither column —
     * so this cannot be used to discover which identifiers exist.
     *
     * @return array<string, string>
     */
    private function credentials(): array
    {
        $login = trim((string) $this->input('login'));
        $field = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'employee_id';

        return [$field => $login, 'password' => (string) $this->input('password')];
    }

    /**
     * The account a refused attempt was aimed at, if there is one.
     *
     * Never used to decide anything: the refusal has already been issued by
     * the time this is called, and the message it carries names neither
     * column. It exists so a person reading their own sign-in history can
     * see the attempts that failed against their account, which is the whole
     * point of recording them.
     *
     * @param  array<string, string>  $credentials
     */
    private function accountFor(array $credentials): ?User
    {
        $field = array_key_exists('email', $credentials) ? 'email' : 'employee_id';

        return User::query()->where($field, $credentials[$field])->first();
    }

    /**
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'login' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Keyed on the identifier as typed, which is the same shape it has always
     * had. Somebody who knows both of an account's identifiers has two
     * buckets of five rather than one, and that is the honest trade for one
     * field accepting two vocabularies: the alternative is resolving the
     * account before the throttle runs, which turns the limiter into a probe
     * for which identifiers exist.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower(trim((string) $this->input('login'))).'|'.$this->ip());
    }
}
