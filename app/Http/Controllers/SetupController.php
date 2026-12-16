<?php

namespace App\Http\Controllers;

use App\Services\Setup\SetupInspector;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Is this installation ready to be used?
 *
 * One screen, no settings and nothing to save: everything it reports is a fact
 * about the *server* — a symlink, a permission, an extension, a daemon, a cron
 * entry, a consent, a compiled bundle — and not one of them is a row this
 * application could write. Which is exactly why the screen is worth having: a
 * missing `storage:link` or an absent Reverb does not announce itself, it makes
 * some other feature look broken. The preview that only appeared after a reload
 * was a websocket daemon that was not running.
 *
 * **It is gated on the role rather than on a permission, and that is the
 * narrower answer rather than the lazier one.** Every other module here carries
 * `{module}.{action}` because an administrator decides who holds it. This one is
 * about whether the application was deployed correctly, and the remedy for
 * every line on it is a shell on the server — so there is nobody to grant it to
 * who is not already SUPERADMIN. A permission would be a checkbox on the roles
 * screen that hands somebody a diagnosis of a machine they cannot reach, and
 * `App\Support\Modules` deliberately holds only permissions that gate something
 * an administrator would really vary.
 *
 * Refreshing is a reload of the page, because every check is read live on each
 * render. There is no cache to bust and no "last run" to go stale.
 */
class SetupController extends Controller
{
    public function index(SetupInspector $inspector): Response
    {
        return Inertia::render('setup/index', [
            'groups' => $inspector->groups(),
            'summary' => $inspector->summary(),
            'environment' => app()->environment(),
        ]);
    }
}
