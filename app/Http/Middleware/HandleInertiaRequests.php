<?php

namespace App\Http\Middleware;

use App\Http\Controllers\NotificationController;
use App\Models\AccessRequest;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * `auth.permissions` is a flat list of permission names, and it is what
     * AdminShell filters its sidebar against. It is deliberately **not** lazy:
     * the shell renders on every authenticated page, so a lazy prop would just
     * be resolved every time anyway, and a page that forgot to request it
     * would render a sidebar with nothing in it.
     *
     * It is for *navigation and affordances* only. A button's visibility comes
     * from a server-computed `can` prop on the page (see
     * DocumentController::showPayload()), and the real gate is the route
     * middleware plus the policies — never this array.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    // The shell's header renders a face, so both halves of the
                    // avatar answer travel with every page.
                    'profile_image' => $user->profile_image,
                    'avatar_seed' => $user->avatar_seed,
                    'employee_id' => $user->employee_id,
                    'division' => $user->division?->name,
                    'section' => $user->section?->name,
                ] : null,
                // A user holds exactly one role; the first is the one.
                'role' => $user?->getRoleNames()->first(),
                'permissions' => $user ? $user->getAllPermissions()->pluck('name')->all() : [],
                /*
                 * When this session goes stale if nothing else is asked of the
                 * server, as a unix timestamp in milliseconds.
                 *
                 * The page counts down to *this* rather than watching the
                 * pointer and the keyboard for itself. A client-side idle
                 * tracker is a second definition of the same thing and it
                 * disagrees with the first: the framework slides the expiry on
                 * every request, including the ones a page makes on its own,
                 * so a tracker measuring human activity warns somebody whose
                 * session is in no danger — and, worse, promises a minute to
                 * somebody whose session has already gone.
                 *
                 * It rides on every response because every response is what
                 * refreshes it; there is nothing to subscribe to.
                 */
                'expires_at' => $user
                    ? (now()->addMinutes((int) config('session.lifetime'))->valueOf())
                    : null,
            ],
            // The header bell. Lazy so a page that never renders it pays nothing.
            /*
             * A document somebody was just refused, so the error modal can
             * offer to ask for it.
             *
             * A sibling prop, **not** a third flash key: `success` and `error`
             * being the only two is a rule, and this is not a message. It
             * carries the code alone — the title would disclose the subject of
             * a document to somebody who was just told they may not read it.
             */
            'accessRequest' => fn (): ?array => $request->session()->get('access_request'),
            /*
             * Recovery codes, the one time they exist outside somebody's
             * hands.
             *
             * A sibling prop for the same reason `accessRequest` is one:
             * `success` and `error` being the only two flash *messages* is a
             * rule, and a list of one-time passwords is not a message. They
             * are stored hashed, so this is the only moment they can be
             * shown at all — which is why the page that receives them says
             * so rather than offering a way back to them.
             */
            'recoveryCodes' => fn (): ?array => $request->session()->get('recoveryCodes'),
            /*
             * Just the count, so the header badge is right before anybody
             * clicks. The rows themselves are fetched by the modal — a
             * worklist opened occasionally should not ride on every page.
             */
            'accessRequests' => fn (): array => [
                'pending' => $request->user()
                    ? AccessRequest::query()->where('owner_id', $request->user()->id)->pending()->count()
                    : 0,
            ],
            'notifications' => fn (): ?array => $user
                ? NotificationController::feedFor($user)
                : null,
            // Every controller flashes exactly these two keys. Both shells watch
            // them and open a FeedbackModal; there is no toast component.
            'flash' => [
                'success' => fn (): ?string => $request->session()->get('success'),
                'error' => fn (): ?string => $request->session()->get('error'),
            ],
        ];
    }
}
