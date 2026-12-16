# Account

Profile details, password change, account deletion and the theme switch, on one tabbed page.

## Key files

| File | Role |
| --- | --- |
| `app/Http/Controllers/ProfileController.php` | Show, update, delete |
| `app/Http/Requests/ProfileUpdateRequest.php` | Name required, email optional |
| `app/Http/Controllers/Auth/PasswordController.php` | The password change |
| `resources/js/pages/account/index.js` | The page |
| `resources/js/components/ThemeToggle.js` | Light/dark |
| `app/Http/Controllers/Auth/TwoFactorController.php` | Enrol, confirm, regenerate codes, disable, challenge |
| `app/Support/Totp.php` | RFC 6238, written here rather than pulled in |
| `app/Models/SignInAttempt.php` | Every attempt, succeeded or not |
| `resources/js/pages/auth/two-factor.js` | The challenge page |
| `resources/js/components/StorageAllowance.js` | What this account occupies against its allowance |

## Tabs

`profile`, `password`, `security`, `danger`, held in the query string by `useUrlTab` so a tab can be linked and survives a reload. The default (`profile`) is kept out of the URL.

Employee ID, division and section are read-only here — they are administrator-managed, from the Users module.

The name is edited as **First name** and **Last name**. `users.name` is assembled from the two by the model and is not an input on this form; `ProfileUpdateRequest` refuses it for that reason.

## The security tab

Three things, each closing a gap that was invisible rather than merely open.

**A sign-in audit.** `sign_in_attempts` records every attempt with the identifier **as typed** — resolving it to an account first would mean the table could not record an attempt against an identifier that does not exist, which is the shape of a password spray. No password material, user agent bounded to 512. `LoginRequest` resolves the account *after* the refusal, so the record cannot become a timing oracle. The page lists the signed-in account's own last twenty and nobody else's: a defence for the person, not a report for an administrator.

**A password policy**, `Password::defaults()` in `AppServiceProvider` — ten characters, mixed case, a number — so it governs every path that sets a password. `uncompromised()` is deliberately absent: a network call that fails open reads on screen as a check that is running when it is not.

**TOTP.** A secret is written by `enable()` with `two_factor_confirmed_at` null, and **nothing in the sign-in path looks at an unconfirmed secret** — that is the difference between a second factor and a lockout. Ten recovery codes, each usable once, shown exactly once and stored **hashed** rather than encrypted: the secret must be read back to compute a code, where a recovery code only ever has to be compared. The challenge is in the `guest` group behind `throttle:6,1`, with only the account id and a remember flag in the session — the user is signed out between the password and the code.

## Storage

`StorageAllowance` draws what the account occupies against its allowance, with the same figures a refused upload would quote. The trash and superseded versions count; the note says so, because emptying the trash is the one act that gives the space back and only this person can do it. See `files.md` → Storage allowances.

## Traps

> **Email is optional.** Sign-in is by employee ID; `users.email` exists only so Laravel's password broker has something to look an account up by. `ProfileUpdateRequest` validates it as `nullable`. It originally required an `email` column that did not exist on the table at all.

> **The email switch is disabled without an address, and says why.** `email_notifications` defaults to true, so giving an address is what turns email on; with the field empty the control would silently do nothing. The page is also told whether a mailer is configured *and* whether it delivers (a `log` mailer is the first and not the second), both from `App\Support\Notifier`, because a switch promising delivery on an install that has none is one people act on once and never trust again.

> **`email_notifications` is validated `sometimes`, not `nullable`.** An unchecked switch posts `false`, and a request that omits the field — anything written before it existed — must leave the preference alone rather than reset it.

> **There is no email verification.** `users` has no `email_verified_at` and `User` does not implement `MustVerifyEmail`, so changing an address verifies nothing. `ProfileController::update()` must not reintroduce an `email_verified_at = null` write.

> **Recovery codes ride as a sibling prop, not a third flash key.** `HandleInertiaRequests` shares exactly `success` and `error`; the one-shot list is `recoveryCodes` beside them, because it is a payload rather than a message and a third flash key would be a convention broken for one screen.

> **Enrolment is a `fetch`, not an Inertia visit.** `enable()` answers JSON with the secret, the `otpauth://` URI and the symbol; an Inertia visit would push a history entry and re-render the page around a secret that is not yet a credential.

> The password form posts to `PUT /password` and puts its errors in the `updatePassword` bag; deletion uses the `userDeletion` bag. Both are scoped so they cannot collide with the profile form on the same page.

> Deleting an account does **not** delete the documents that account uploaded — the office register keeps them and their tracking history stays intact. The page says so.

This whole page was unreachable before the port: `profile/edit.blade.php` used `<x-app-layout>` with a `$slot` the layout never rendered, called `route('password.update')` and `route('verification.send')` (neither registered), and read `$user->email`.

## The avatar

Three answers, in order: the uploaded photo, a generated avatar from the seed the person picked, or a generated avatar from **their name**. The third is the normal state and needs no choosing, which is the point — every account has a distinct, stable face from the moment it exists.

`AvatarField` on the Profile tab posts to `POST /profile/avatar` on its own, so changing a face does not resubmit a half-corrected surname; `DELETE /profile/avatar` returns to the name-derived default. The Users form uses the same component against `/users/{id}/avatar`, and on the *create* form the choice rides along with the create request because there is no account yet to post to.

> **Trap.** A photo and a seed are **exclusive**. `ProfileImageService` clears whichever was not sent and deletes the bytes the photo was using — an account holding both would render differently depending on which screen read it first, and an unreferenced file on disk is a leak no later change can reach.

> **Trap.** "Remove" is not "no avatar". The flash says so deliberately: with neither a photo nor a seed the face is generated from the name, so a message reading "photo removed" would make the next screen look broken.

> **The generated image comes from this server, not from DiceBear.** `GET /avatars/face.svg?seed=…` (`App\Http\Controllers\AvatarController`) fetches the drawing once, writes it to the local disk and serves it with a year of `immutable`; every later request is a local read and then the browser's own cache. It used to be the browser's own cross-origin request, per face, per page view — so a list of thirty staff was thirty requests queued behind one host, staggered on a good line and hanging until they timed out on a LAN with no route out, all of them re-asking a question already answered, since a face is a pure function of its seed.
>
> **Trap.** A failure must never be cached: an unreachable DiceBear serves initials drawn by the controller and marked `no-store`, and a reply that is not an SVG is a failure whatever its status code — otherwise one outage freezes a face as initials for the year the headers promise. `UserAvatar` keeps its own `@error` fallback as well, and draws the initials *behind* every image so a slow one is never an empty circle.
>
> Nothing but the seed ever leaves — a name at worst, never an identifier anyone could look an account up by — and now it leaves this server once per distinct seed rather than every reader's browser on every page view. The style (`voxel-art`) and the framing (`scale=1.25`, DiceBear's own Close Up preset) are stated in both `resources/js/avatar.js` and the controller, because that is where the drawing is obtained; change one and change the other. `users.avatar_seed` stores a *seed*, never a URL, so changing either is a change to those files rather than a rewrite of every row.
