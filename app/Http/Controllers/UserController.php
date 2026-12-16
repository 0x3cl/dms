<?php

namespace App\Http\Controllers;

use App\Models\Division;
use App\Models\Section;
use App\Models\User;
use App\Services\Files\DeletionConfirmation;
use App\Services\Files\OwnershipTransferService;
use App\Services\Files\StorageQuota;
use App\Services\ProfileImageService;
use App\Support\Roles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Accounts: who can sign in, which office they sit in, and what role they hold.
 *
 * This replaced the staff directory, which was a second record of the same
 * people with no sign-in attached. There is one person per row now, and the
 * screen that lists them is the screen that grants their access — which is why
 * the module is SUPERADMIN's and not part of Staff's floor.
 *
 * The screen is two tabs over one account: Personal Information, which is the
 * office's record of them, and Security & Password, which is their access. They
 * post to different endpoints because they are different grants of trust and
 * fail differently — a rejected password does not discard a corrected surname.
 */
class UserController extends Controller
{
    public function __construct(
        private readonly OwnershipTransferService $transfers,
        private readonly ProfileImageService $images,
        private readonly DeletionConfirmation $confirmation,
        private readonly StorageQuota $quota,
    ) {}

    public function index(Request $request): Response
    {
        $entries = $this->entries($request);
        $search = $request->string('search')->toString();
        $section = $request->integer('section') ?: null;
        $role = $request->string('role')->toString();

        /*
         * Open accounts, or the closed ones.
         *
         * Closing is a soft delete and always was — the row stays, everything
         * it owns still knows who owns it, and the audit trail still names
         * it. What was missing was a screen: a closed account appeared
         * nowhere, so reopening one meant a hand-written UPDATE and the
         * dialog's promise that nothing was deleted was true of the table and
         * unverifiable from the application. It is a tab and not a second
         * page, for the reason the register's Deleted tab is one: which
         * subset of a list somebody wants is a filter.
         */
        $status = $request->string('status')->toString() === 'closed' ? 'closed' : 'open';

        return Inertia::render('users/index', [
            'users' => User::query()
                ->when($status === 'closed', fn ($query) => $query->onlyTrashed())
                ->with(['division:id,name', 'section:id,name', 'roles:id,name'])
                ->matching($search)
                ->when($section, fn ($query) => $query->where('section_id', $section))
                ->when($role !== '', fn ($query) => $query->whereHas('roles', fn ($roles) => $roles->where('name', $role)))
                ->orderBy('last_name')
                ->orderBy('first_name')
                ->paginate($entries)
                ->withQueryString(),
            'sections' => $this->sectionOptions(),
            'roles' => $this->roleNames(),
            'filters' => [
                'entries' => $entries,
                'search' => $search,
                'section' => $section,
                'role' => $role,
                'status' => $status,
            ],
            // Only when there is one, exactly as the register's Deleted tab
            // appears only when something is withdrawn: a tab that is always
            // empty is a tab people learn to ignore.
            'closed_count' => User::onlyTrashed()->count(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('users/form', $this->formPayload(null));
    }

    public function show(User $user): RedirectResponse
    {
        return to_route('users.edit', $user);
    }

    public function edit(User $user): Response
    {
        return Inertia::render('users/form', $this->formPayload($user));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            ...$this->rules(null),
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'profile_image' => ProfileImageService::RULES,
            'avatar_seed' => ['nullable', 'string', 'max:'.ProfileImageService::SEED_MAX],
        ]);

        $user = User::create([
            ...collect($validated)
                ->except(['role', 'password', 'password_confirmation', 'profile_image', 'avatar_seed', 'storage_quota_mb'])
                ->all(),
            'storage_quota_bytes' => self::quotaBytes($validated),
            'password' => Hash::make($validated['password']),
        ]);

        // Taken in the same request as the rest of the account, because a
        // person and their photo arrive together; on an existing account it is
        // its own endpoint, since editing a surname should not re-upload a
        // picture that has not changed.
        if ($request->hasFile('profile_image')) {
            $this->images->store($user, $request->file('profile_image'));
        } elseif (($validated['avatar_seed'] ?? null) !== null) {
            $this->images->chooseSeed($user, (string) $validated['avatar_seed']);
        }

        $user->syncRoles([$validated['role']]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return to_route('users.index')->with('success', 'Account created.');
    }

    /**
     * The Personal Information tab, plus the role.
     *
     * `name` is not accepted and not written — the model assembles it from the
     * two halves on save, because every audit snapshot reads it.
     */
    public function update(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate($this->rules($user));

        if ($validated['role'] !== $this->roleOf($user)) {
            if ($refusal = $this->refuseRoleChange($request, $user, $validated['role'])) {
                return $refusal;
            }

            $user->syncRoles([$validated['role']]);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        $user->update([
            ...collect($validated)->except(['role', 'storage_quota_mb'])->all(),
            'storage_quota_bytes' => self::quotaBytes($validated),
        ]);

        return to_route('users.edit', $user)->with('success', 'Account updated.');
    }

    /**
     * Set someone else's password.
     *
     * No `current_password` rule, unlike Auth\PasswordController: an
     * administrator resetting an account does not know what it was, and that is
     * the whole reason this endpoint exists. The gate is `users.write` on the
     * route, not knowledge of the old secret.
     *
     * Errors go in the `updatePassword` bag so the Security tab shows them
     * without touching the Personal Information form on the same page.
     */
    public function updatePassword(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validateWithBag('updatePassword', [
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $user->update(['password' => Hash::make($validated['password'])]);

        return to_route('users.edit', ['user' => $user, 'tab' => 'security'])
            ->with('success', 'Password set for '.$user->name.'.');
    }

    /**
     * Close an account.
     *
     * An account that still owns storage cannot go *silently*: its files would
     * point at a sign-in nobody can use and nothing would say so. So the
     * request has to state what happens to them — hand them to a named
     * account, or `keep_files` to leave them with the closed one — and is
     * refused with a count if it states neither.
     *
     * Closing never deletes a file either way. This is the one place the two
     * differ from /account, which has no `keep_files`: the person closing their
     * own account is not the person who would have to go and find those files
     * afterwards, and the administrator doing it here is.
     *
     * The actor recorded on the transfer is the administrator doing it, not the
     * account being closed — that is the one difference from the self-service
     * flow, and it is the difference the activity trail should show.
     *
     * The delete is soft: the account cannot sign in, and every audit row and
     * remaining link stays intact.
     */
    public function destroy(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'transfer_to' => ['nullable', 'integer', 'exists:users,id'],
            'keep_files' => ['nullable', 'boolean'],
        ]);

        if ($user->is($request->user())) {
            return back()->with('error', 'Close your own account from My Account, where it asks for your password.');
        }

        if ($this->isLastSuperadmin($user)) {
            return back()->with('error', 'This is the only '.Roles::SUPERADMIN.' account. Promote somebody else before closing it.');
        }

        $holdings = $this->transfers->holdings($user);

        /*
         * Two answers, and the request has to give one of them.
         *
         * Handing everything over is still the usual one: somebody leaves, a
         * colleague takes their work on, and every file has a live owner who
         * can edit, move and share it.
         *
         * `keep_files` is the other, and it closes the account while leaving
         * every file, folder and tracked document exactly where it is, owned by
         * the closed account. Nothing is deleted — not a byte, not a row, not a
         * tracking code. What it costs is reach: the owner can no longer sign
         * in, so those items are reachable only through `files.manage` (Browse
         * Storage lists a closed account for exactly this reason), through a
         * share already on them, and through a tracked document's own rule.
         *
         * It is a named choice rather than the default because that cost is
         * invisible on this screen, and an administrator who meant to hand the
         * files on must not orphan them by leaving a picker blank.
         */
        if ($holdings['total'] > 0 && empty($validated['transfer_to']) && ! ($validated['keep_files'] ?? false)) {
            return back()->with('error', 'That account still holds '.$holdings['total'].' item(s). Hand them to someone, or choose to leave them with the closed account.');
        }

        if (! empty($validated['transfer_to'])) {
            $this->transfers->transfer(
                $user,
                User::query()->findOrFail($validated['transfer_to']),
                $request->user(),
                $request,
            );
        }

        $user->delete();

        $message = $holdings['total'] > 0 && empty($validated['transfer_to'])
            ? 'Account closed. Its '.$holdings['total'].' item(s) were kept and stay in Browse Storage under its name.'
            : 'Account closed.';

        return to_route('users.index')->with('success', $message);
    }

    /**
     * Reopen a closed account.
     *
     * The other half of a soft delete, and the reason closing can be offered
     * as a reversible act at all: the row, its role, its office and
     * everything it owns were never touched, so this is one column cleared.
     * Nothing is handed back, because nothing was taken away — a transfer
     * made at closing time is a transfer, and reopening the account does not
     * unmake somebody else's ownership of the files they have been working on
     * since.
     */
    public function restore(Request $request, User $user): RedirectResponse
    {
        if (! $user->trashed()) {
            return back()->with('error', 'That account is already open.');
        }

        $user->restore();

        return back()->with('success', $user->name.' can sign in again.');
    }

    /**
     * Erase a closed account for good.
     *
     * Only out of the closed list, exactly as a file purge is only out of the
     * trash: erasing a live account would be a delete with no step between it
     * and the directory. And only when it holds nothing — `files.user_id` and
     * `folders.user_id` are `nullOnDelete`, so a purge with storage still on
     * the account produces files owned by nobody, which is precisely what the
     * "leave them with the closed account" answer promised not to do. The
     * refusal says the count and the way out.
     *
     * The audit trail survives it. Every history column pointing at a user is
     * `nullOnDelete` beside a name snapshot, which is the whole reason that
     * convention exists: what a person did is a fact about then, and it has
     * to outlive the record of who they are.
     */
    public function purge(Request $request, User $user): RedirectResponse
    {
        if (! $user->trashed()) {
            return back()->with('error', 'Close this account before deleting it permanently.');
        }

        if ($user->is($request->user())) {
            return back()->with('error', 'You cannot delete your own account from here.');
        }

        $validated = $request->validate([
            'confirmation' => ['required', 'string', 'size:4'],
        ]);

        $this->confirmation->assert($request, DeletionConfirmation::PURPOSE_PURGE, $validated['confirmation']);

        $holdings = $this->transfers->holdings($user);

        if ($holdings['total'] > 0) {
            return back()->with('error', 'That account still holds '.$holdings['total'].' item(s). Reopen it and close it again, handing them to somebody, before deleting it permanently.');
        }

        $name = $user->name;

        $user->forceDelete();

        return back()->with('success', $name.' has been permanently deleted. The audit trail keeps their name.');
    }

    /**
     * Set or replace somebody's avatar.
     *
     * Gated on `users.write` like the rest of the Personal Information tab: a
     * photo is part of the office's record of a person, not of their access.
     */
    public function updateAvatar(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validateWithBag('updateAvatar', [
            'profile_image' => array_merge(['required_without:avatar_seed'], ProfileImageService::RULES),
            'avatar_seed' => ['required_without:profile_image', 'nullable', 'string', 'max:'.ProfileImageService::SEED_MAX],
        ]);

        if ($request->hasFile('profile_image')) {
            $this->images->store($user, $request->file('profile_image'));

            return to_route('users.edit', $user)->with('success', 'Profile photo updated.');
        }

        $this->images->chooseSeed($user, (string) $validated['avatar_seed']);

        return to_route('users.edit', $user)->with('success', 'Avatar updated.');
    }

    public function destroyAvatar(User $user): RedirectResponse
    {
        $this->images->remove($user);

        // An account with neither a photo nor a seed still has a face,
        // generated from its name.
        return to_route('users.edit', $user)->with('success', 'Back to the avatar generated from the name.');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(?User $user): array
    {
        $ignore = $user ? ",{$user->id}" : '';

        return [
            'employee_id' => ['required', 'string', 'max:50', "unique:users,employee_id{$ignore}"],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', "unique:users,email{$ignore}"],
            'division_id' => ['required', 'exists:divisions,id'],
            'section_id' => ['required', 'exists:sections,id'],
            'role' => ['required', 'string', 'exists:roles,name'],

            /*
             * The per-account override, in MB, and **nullable rather than
             * zero-defaulted**: null is "whatever the office's policy says",
             * which is what almost every account should be, while a real 0 is
             * an administrator saying this one account is unbounded. Collapsing
             * the two would make the policy unoverridable in the one direction
             * somebody actually needs.
             */
            'storage_quota_mb' => ['nullable', 'integer', 'min:0', 'max:10485760'],
        ];
    }

    /**
     * Two ways a role change locks the application out of its own access model,
     * both refused on the server rather than only hidden on the form.
     */
    private function refuseRoleChange(Request $request, User $user, string $to): ?RedirectResponse
    {
        if ($user->is($request->user())) {
            return back()->with('error', 'You cannot change your own role. Ask another '.Roles::SUPERADMIN.' to do it.');
        }

        if ($to !== Roles::SUPERADMIN && $this->isLastSuperadmin($user)) {
            return back()->with('error', 'This is the only '.Roles::SUPERADMIN.' account. Promote somebody else first.');
        }

        return null;
    }

    /**
     * An install with no SUPERADMIN cannot grant itself one back: the screen
     * that hands out roles is the screen only SUPERADMIN reaches.
     */
    private function isLastSuperadmin(User $user): bool
    {
        if ($this->roleOf($user) !== Roles::SUPERADMIN) {
            return false;
        }

        return User::query()
            ->whereKeyNot($user->id)
            ->whereHas('roles', fn ($roles) => $roles->where('name', Roles::SUPERADMIN))
            ->doesntExist();
    }

    /**
     * A user holds exactly one role, so the first is the one.
     */
    private function roleOf(User $user): ?string
    {
        return $user->getRoleNames()->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function formPayload(?User $user): array
    {
        return [
            'user' => $user ? [
                'id' => $user->id,
                'employee_id' => $user->employee_id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'name' => $user->name,
                'profile_image' => $user->profile_image,
                'avatar_seed' => $user->avatar_seed,
                'email' => $user->email,
                'division_id' => $user->division_id,
                'section_id' => $user->section_id,
                'role' => $this->roleOf($user),
                'storage_quota_mb' => $user->storage_quota_bytes === null
                    ? null
                    : (int) floor(((int) $user->storage_quota_bytes) / (1024 * 1024)),
            ] : null,
            // Both numbers, so the field can say what leaving it blank means
            // and what the account is actually using against it.
            'storage' => $user ? $this->quota->summaryFor($user) : null,
            'defaultQuotaBytes' => $this->quota->limitFor(new User),
            // Divisions carry their sections, so the section picker narrows
            // client-side without the round trip the by-division endpoint
            // would cost on every change.
            'divisions' => Division::query()
                ->with('sections:id,division_id,name')
                ->orderBy('name')
                ->get(['id', 'name']),
            'roles' => $this->roleNames(),
            'defaultRole' => Roles::STAFF,
            // What closing this account would leave behind, so the screen can
            // ask before the fact rather than orphan it silently.
            'holdings' => $user ? $this->transfers->holdings($user) : null,
            'transferTargets' => $user ? $this->transferTargets($user) : [],
            'can' => [
                // Both of these are re-checked on the server; the flags only
                // keep the form from offering what it would refuse.
                'editRole' => $user === null || ! ($user->is(request()->user()) || $this->isLastSuperadmin($user)),
                'delete' => $user !== null
                    && ! $user->is(request()->user())
                    && ! $this->isLastSuperadmin($user)
                    && request()->user()->can('users.delete'),
            ],
        ];
    }

    /**
     * MB in the form, bytes in the column.
     *
     * An empty field is null and not 0 — see the rule's own comment.
     *
     * @param  array<string, mixed>  $validated
     */
    private static function quotaBytes(array $validated): ?int
    {
        $mb = $validated['storage_quota_mb'] ?? null;

        return $mb === null || $mb === '' ? null : ((int) $mb) * 1024 * 1024;
    }

    /**
     * Every role an administrator may assign, taken from the roles table rather
     * than a constant — a role created on the roles screen is assignable here
     * the moment it exists, which is what makes that screen mean anything.
     *
     * @return array<int, string>
     */
    private function roleNames(): array
    {
        return Role::query()->orderBy('name')->pluck('name')->all();
    }

    /**
     * A section name is not unique across divisions, so each option carries its
     * division.
     *
     * @return array<int, array<string, mixed>>
     */
    private function sectionOptions(): array
    {
        return Section::query()
            ->with('division:id,name')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'division_id'])
            ->map(fn ($section) => [
                'id' => $section->id,
                'name' => $section->name,
                'division' => $section->division?->name,
            ])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function transferTargets(User $user): array
    {
        return User::query()
            ->whereKeyNot($user->id)
            ->orderBy('name')
            ->get(['id', 'name', 'employee_id'])
            ->map(fn (User $candidate) => [
                'id' => $candidate->id,
                'name' => $candidate->name.' ('.$candidate->employee_id.')',
            ])
            ->all();
    }

    private function entries(Request $request): int
    {
        $entries = $request->integer('entries', 10);

        return in_array($entries, [10, 25, 50], true) ? $entries : 10;
    }
}
