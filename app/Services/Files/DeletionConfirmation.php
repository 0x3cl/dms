<?php

namespace App\Services\Files;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The four-digit code a **permanent** deletion has to be confirmed with.
 *
 * A typed code is a speed bump, not an authorization: whoever asks for one is
 * already allowed to delete the thing. What it defends against is the muscle
 * memory that clicks the second button of a dialog without reading the first
 * line — which, on a recursive folder purge, is the difference between losing
 * one file and losing a year of them.
 *
 * It is **issued and verified by the server**, not generated in the browser.
 * A code the page invents and checks itself is a label on a button: the request
 * underneath it still deletes on its own, so anything that posts directly — a
 * replayed form, a script, a stale tab — bypasses the whole thing. The code
 * lives in the session, is spent on use, and expires, so a confirmation cannot
 * be harvested once and reused.
 *
 * **It is spent where the outcome reaches other people, not merely where it is
 * irreversible.** Moving a file to the trash carries no code: it is reversible
 * from a screen named after undoing it, and friction applied to everything is
 * friction that stops being read — people learn to type the digits to get past
 * the dialog, which is the habit the code exists to interrupt.
 *
 * Withdrawing a **document** carries one even though it too can be undone, and
 * that is the office's call rather than a drift in the rule above. A file in
 * personal storage is one person's; a document on the register is a record
 * other people hold the tracking code for, and withdrawing it stops a printed
 * label opening, cuts off every reader it was shared with, and does so without
 * telling any of them. The people who find out are not in the room, so the
 * dialog is the only place the cost can be stated — and a row action sitting a
 * few pixels from Edit is exactly where a misclick lands.
 *
 * Deleting a **backup archive** carries one too, and it is the strongest case of
 * the three: an archive is the only copy of a state of this application that
 * exists anywhere, the people it protects are not in the room and never were,
 * and the thing somebody is confirming is not "remove this file" but "give up
 * the ability to go back to this day". It is also the one act here whose cost is
 * invisible on screen until it is needed.
 *
 * `$purpose` is what binds a code to the act it was issued for: a code minted
 * for a withdrawal must not satisfy a purge, which is the one act nothing can
 * undo. Each purpose has its own session key for that reason.
 */
class DeletionConfirmation
{
    public const PURPOSE_PURGE = 'purge';

    /** Taking a document off the register; reversible, and still confirmed. */
    public const PURPOSE_WITHDRAW = 'withdraw';

    /** Erasing a stored backup archive. Nothing anywhere holds another copy. */
    public const PURPOSE_BACKUP = 'backup';

    /**
     * Every purpose a code may be minted for.
     *
     * This constant is the whole server-side vocabulary: the minting endpoints
     * validate against it, so a purpose nothing will ever check cannot be
     * handed out — a code issued for nothing is a credential issued for nothing.
     */
    public const PURPOSES = [self::PURPOSE_PURGE, self::PURPOSE_WITHDRAW, self::PURPOSE_BACKUP];

    /** How long an issued code stays good. */
    private const TTL_SECONDS = 600;

    /**
     * Mint a code for this purpose and remember it.
     *
     * Issuing again replaces the previous one, so the code on screen is always
     * the only one that works — two live codes would mean a dialog opened,
     * abandoned and reopened could be confirmed with the number the person
     * happened to still have written down.
     */
    public function issue(Request $request, string $purpose): string
    {
        $code = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);

        $request->session()->put($this->key($purpose), [
            'code' => $code,
            'issued_at' => now()->timestamp,
        ]);

        return $code;
    }

    /**
     * Spend the code, or refuse.
     *
     * Spent on success as well as on expiry: a confirmation is for one
     * operation, and leaving it in the session would let the next request
     * through without the person seeing a dialog at all.
     */
    public function assert(Request $request, string $purpose, ?string $given): void
    {
        $stored = $request->session()->get($this->key($purpose));
        $request->session()->forget($this->key($purpose));

        if (! is_array($stored) || ! isset($stored['code'], $stored['issued_at'])) {
            $this->refuse('Ask for a new confirmation code and try again.');
        }

        if (now()->timestamp - (int) $stored['issued_at'] > self::TTL_SECONDS) {
            $this->refuse('That confirmation code has expired. Ask for a new one.');
        }

        // hash_equals rather than ===: there are only ten thousand codes, so
        // they are guessable by anyone who can replay the request. Comparing in
        // constant time costs nothing and keeps the dialog from leaking which
        // digits were right.
        if (! is_string($given) || ! hash_equals((string) $stored['code'], $given)) {
            $this->refuse('That confirmation code does not match the one shown.');
        }
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['confirmation' => $message]);
    }

    /**
     * The session key a purpose's code lives under.
     *
     * The `files.` prefix is a slight misnomer now that a backup archive is one
     * of the purposes, and it is left alone deliberately: renaming it would
     * invalidate every code already issued, so a dialog somebody has open right
     * now would stop accepting the digits printed in front of them. The prefix
     * is private to this class and nothing reads it.
     */
    private function key(string $purpose): string
    {
        return "files.confirmation.{$purpose}";
    }
}
