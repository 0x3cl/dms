<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\HoldTheOpenEditor;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function () {
            // Breeze's auth routes (password reset, email verification, password
            // confirmation) were never registered before, which left those pages
            // unreachable. They are part of the app now.
            Route::middleware('web')
                ->group(base_path('routes/auth.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        /*
         * **The document editor's requests are not trimmed, and empty is not
         * turned into null.**
         *
         * Both of those middleware are right for a form field and wrong for a
         * *document*. `TrimStrings` strips the trailing newline every text file
         * ends with, so opening a `.txt` and saving it unchanged rewrote the
         * file — and `ConvertEmptyStringsToNull` turns a document somebody
         * deliberately cleared into a null that reads as "no body was sent".
         * The editor's whole promise is that what it holds is what the file
         * holds, and neither of those can be true while the framework is
         * reshaping the payload on the way in.
         *
         * Scoped to the editor's own routes rather than exempting a key name
         * globally: `body` is an ordinary field elsewhere — a comment, a
         * remark — where trimming is exactly what should happen.
         */
        /*
         * An unsaved edit holds the application on its own page.
         *
         * Appended to the web group rather than named on a route, because
         * the point of it is every route *except* the editor's own — a list
         * that cannot be maintained by hand. See HoldTheOpenEditor for why
         * this is on the server as well as in the page, and for the three
         * things that stop it becoming a lockout.
         */
        $middleware->web(append: [HoldTheOpenEditor::class]);

        $editorRequest = fn ($request) => $request->is('files/editor/*');

        $middleware->trimStrings([$editorRequest]);
        $middleware->convertEmptyStringsToNull([$editorRequest]);

        // Route-level permission gates. Every module route carries one; see
        // App\Support\Modules for the vocabulary and routes/web.php for the
        // groups.
        $middleware->alias([
            'permission' => PermissionMiddleware::class,
            'role' => RoleMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        /*
         * **A dead session has to answer Inertia in Inertia's own idiom.**
         *
         * This is the oldest defect on this list rather than a new feature's
         * tidying: `session.lifetime` has always expired an idle account, and
         * what the open tab behind it got was never an explanation.
         *
         * A GET visit was redirected to `/login`, which Inertia follows — and
         * then receives a full HTML document, which it cannot use, so it threw
         * *"All Inertia requests must receive a valid Inertia response"* into a
         * white modal. A POST got a 419 and Inertia rendered the framework's
         * own error page inside one. Neither says the words "you were signed
         * out", which is the only thing the reader needed.
         *
         * A 409 carrying `X-Inertia-Location` is how Inertia is told to leave
         * the SPA and do a real browser navigation, which is exactly what
         * signing in again requires: a new CSRF token in a fresh document.
         * Anything that is not an Inertia request — a `fetch` from the editor's
         * autosave, an API client — falls through to the framework untouched,
         * because a redirect is not an answer to those.
         *
         * `TokenMismatchException` and `AuthenticationException` are both
         * handled, and they are not the same event: the session can be gone
         * (no user) or merely re-issued (no matching token), and after an idle
         * timeout which one arrives depends on whether the page's next request
         * was a navigation or a form. The reader does not care, so both answer
         * identically.
         */
        $signedOut = function ($request) {
            if (! $request->header('X-Inertia')) {
                return null;
            }

            // The query parameter is what carries the reason, because there
            // is no session left to flash into — on a token mismatch it has
            // already been re-issued. The login page reads it and says one
            // sentence; see resources/js/pages/auth/login.js.
            return Inertia::location(route('login', ['expired' => 1]));
        };

        $exceptions->render(fn (AuthenticationException $e, $request) => $signedOut($request));
        $exceptions->render(fn (TokenMismatchException $e, $request) => $signedOut($request));

        // A permission failure has to answer in the idiom of whatever asked.
        // A page visit gets a rendered 403; anything else — a form post, a
        // delete — goes back where it came from with the error flash the shell
        // already watches for, because dumping a raw 403 body into an Inertia
        // XHR shows the user nothing at all.
        $exceptions->render(function (UnauthorizedException $e, $request) {
            if ($request->isMethod('GET')) {
                return Inertia::render('errors/403', [
                    'message' => 'You do not have permission to open that page.',
                ])->toResponse($request)->setStatusCode(403);
            }

            return back()->with('error', 'You do not have permission to do that.');
        });

        // A 404 is the most common refusal in this application and it used to
        // be answered by Laravel's default body, which says "404 | NOT FOUND"
        // and nothing else. The page a reader most often reaches it from is a
        // share link, and that reader has no account, no sidebar and no way
        // back — so the answer has to carry the doors with it.
        //
        // Only a page visit renders. An XHR expecting JSON, and anything that
        // is not a GET, falls through to the framework untouched by returning
        // null, because a JSON client asking for a missing record wants a
        // status and not a rendered shell.
        //
        // The wording never distinguishes "revoked" from "never existed" —
        // see resources/js/pages/errors/404.js.
        $exceptions->render(function (NotFoundHttpException $e, $request) {
            if (! $request->isMethod('GET') || $request->expectsJson()) {
                return null;
            }

            return Inertia::render('errors/404', [
                'subject' => match (true) {
                    $request->is('s/*') => 'share',
                    $request->is('files/*', 'documents/*') => 'file',
                    default => 'page',
                },
            ])->toResponse($request)->setStatusCode(404);
        });
    })->create();
