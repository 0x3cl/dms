<?php

namespace App\Http\Middleware;

use App\Models\File;
use App\Models\FileEditDraft;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * While an edit is open and unsaved, every other page sends you back to it.
 *
 * ## Why this is on the server at all
 *
 * The editor guards its own doors — a click, an Inertia visit, the Back
 * button, `beforeunload` — and three of those four are certain. The fourth is
 * not: a typed address, a bookmark, a second tab and a history list all leave
 * without the page ever hearing about it, and the browser's own prompt is a
 * sentence nobody wrote and nothing can act on. A guard that holds for most
 * ways out is the worst kind, because somebody learns to trust it.
 *
 * So the rule is stated once more where it cannot be stepped around, and the
 * page's own guards become what they should always have been: the courteous
 * version, which answers without a round trip.
 *
 * ## Why it cannot become a lockout
 *
 * A draft is deliberately long-lived — that is the whole point of one — so a
 * lock keyed on "does this person have a draft anywhere" would mean a
 * document somebody opened last week quietly holding the entire application
 * shut, with no screen naming it. Three things stop that:
 *
 * - It is keyed on the **session**, not on the row. Only the editor this
 *   browser actually opened holds anything, so a draft from another day, or
 *   from another device, holds nothing.
 * - It is released by **leaving deliberately**. The dialog it redirects to
 *   offers two answers and both of them end the hold: save the version, or
 *   leave without saving, which throws the changes away. There is
 *   deliberately no third answer that walks off and keeps the draft — that
 *   is the arrangement this exists to prevent, since a draft nobody intends
 *   to come back to would hold the application open indefinitely.
 * - It releases **itself** the moment the draft is gone, so a commit, a
 *   discard, or a draft removed by any other means leaves nothing behind.
 */
class HoldTheOpenEditor
{
    /** The session key, named here because three other classes write it. */
    public const KEY = 'editor.holding';

    /** Where the person was trying to go, so the dialog can send them on. */
    public const INTENT = 'editor.holding_intent';

    /**
     * Navigations this may not hold, however much unsaved work is open.
     *
     * The editor's own paths, obviously — holding those would be a redirect
     * loop. And the Google OAuth callback, which is a different reason worth
     * stating: it is a top-level GET navigation carrying a **single-use**
     * authorization code, so redirecting it does not delay the journey, it
     * destroys it. The person would arrive back at the editor, and Cloud Backup
     * would report that no code came back — with nothing on either screen
     * connecting the two.
     *
     * Everything else can wait, which is the whole point of the hold: the
     * destination is kept and the journey is finished once the edit is settled.
     *
     * @var list<string>
     */
    private const PASSES_THROUGH = ['files/editor*', 'cloud-backup/callback'];

    public function handle(Request $request, Closure $next): Response
    {
        $held = $request->session()->get(self::KEY);

        if ($held === null || $request->user() === null) {
            return $next($request);
        }

        /*
         * Only a *navigation*. An Inertia visit announces itself, and a
         * browser marks a page load `navigate` — while an image, a download,
         * a stream, an autosave and a websocket handshake do not, and
         * redirecting any of those would break the editor instead of
         * guarding it. Asking `acceptsHtml()` would not do: an image
         * request sends a wildcard Accept header, which accepts HTML.
         */
        $navigating = $request->hasHeader('X-Inertia')
            || $request->header('Sec-Fetch-Mode') === 'navigate';

        if (! $navigating || ! $request->isMethod('GET') || $request->is(...self::PASSES_THROUGH)) {
            return $next($request);
        }

        /*
         * The hold exists only while the work does. Checked against the row
         * rather than trusted from the session, so a commit, a discard or a
         * draft removed by anything at all ends it without that code having
         * to remember to.
         */
        $unsaved = FileEditDraft::query()
            ->where('user_id', $request->user()->id)
            ->where('file_id', $held)
            ->exists();

        if (! $unsaved) {
            $request->session()->forget(self::KEY);

            return $next($request);
        }

        $file = File::query()->whereKey($held)->first();

        if ($file === null) {
            $request->session()->forget(self::KEY);

            return $next($request);
        }

        // Kept so that leaving can finish the journey this interrupted,
        // rather than dropping somebody back at a page they had already
        // decided to leave.
        $request->session()->put(self::INTENT, $request->fullUrl());

        return redirect()->route('files.editor', ['file' => $file->public_id, 'unsaved' => 1]);
    }
}
