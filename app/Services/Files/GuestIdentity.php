<?php

namespace App\Services\Files;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Who opened a share link, when nobody is signed in.
 *
 * A share link is deliberately unauthenticated — the token is the credential —
 * which left every row it wrote saying "Unknown". For a hand-off trail that is
 * the least useful thing it could say: the whole point of the trail is that
 * somebody can follow where a document went, and "Unknown opened this four
 * times" is indistinguishable from four different people.
 *
 * So a visitor with no account is asked once, on the landing page, and **a
 * name is required**: nothing opens and no byte is served until one is given.
 *
 * Declining used to be an answer — "Stay anonymous" minted a generated handle,
 * "Anonymous Nightwatch", stable for that device, on the reasoning that a
 * reader who does not want to give their name should not be stopped at the
 * door of a document deliberately sent to them. That reasoning was about the
 * reader and the trail is not for the reader. A hand-off history exists so the
 * office can say where a document went, and "Anonymous Nightwatch opened this
 * four times" answers that question no better than "Unknown" did — it is the
 * same gap with a friendlier name on it, and a friendlier name is worse,
 * because it reads like an answer. The button was also the path of least
 * resistance: it sat beside the field, cost one click against typing a name,
 * and was therefore the one most people took.
 *
 * What is given up is real and is the honest price: somebody who will not type
 * a name does not open the document, and asks the person who sent it instead.
 * That is the correct place for that conversation — the uploader can tag them,
 * or decide they should not have it. What is *not* given up is anything about
 * verification: see below.
 *
 * Three things about this are load-bearing.
 *
 * **It is not authentication and must never be read as any.** Nothing is
 * verified, so the name decides nothing — not access, not ability, not which
 * link resolves. It is a label on an audit row and that is all it may ever be,
 * which is why it is snapshotted as a name with a null `actor_id` rather than
 * being allowed anywhere near a `User`.
 *
 * **It is stored on the device, not against the link.** Two people sent the
 * same URL are two visitors and must read as two rows; one person opening it
 * on their phone and again on their laptop is, unavoidably, two as well. A
 * device is the closest thing to a person that exists here.
 *
 * **The cookie carries no token.** It holds a handle and a display name, so a
 * stolen cookie grants nothing: whoever has it still needs the link.
 */
class GuestIdentity
{
    public const COOKIE = 'dms_visitor';

    /** A year — long enough that a returning reader is recognised as the same one. */
    public const TTL_MINUTES = 525600;

    /**
     * The shortest thing accepted as a name.
     *
     * A single character is not one, and the field is the only thing standing
     * between the trail and a row that says nothing. It is deliberately not
     * higher: this is a label, not an identity document, and an office that
     * uses initials is not wrong.
     */
    public const MIN_LENGTH = 2;

    /**
     * The visitor this request carries, or null when they have not answered yet.
     *
     * Shaped rather than returned raw, because the cookie is attacker-editable
     * by definition — it is on their own machine. A malformed or oversized one
     * is treated as absent rather than trusted into an audit row.
     *
     * @return array{handle: string, name: string}|null
     */
    public function current(Request $request): ?array
    {
        $raw = $request->cookie(self::COOKIE);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded) || ! isset($decoded['handle'], $decoded['name'])) {
            return null;
        }

        $handle = (string) $decoded['handle'];
        $name = $this->clean((string) $decoded['name']);

        if ($handle === '' || $name === '' || ! preg_match('/^[A-Za-z0-9]{1,32}$/', $handle)) {
            return null;
        }

        /*
         * A cookie minted while "Stay anonymous" existed reads as *not yet
         * answered*, so that device is asked again.
         *
         * Honouring it would be the rule surviving its own removal: those are
         * exactly the rows the trail cannot use, and they would go on being
         * written for a year — the cookie's lifetime — after the button went.
         * Nothing is lost by asking again, because nothing about that cookie
         * was ever verified.
         */
        if (($decoded['anonymous'] ?? false) === true) {
            return null;
        }

        return [
            'handle' => $handle,
            'name' => $name,
        ];
    }

    /**
     * Mint an identity for this device.
     *
     * The name is required and is cleaned here as well as validated at the
     * request, because this is the one place it becomes the thing an audit row
     * carries — a caller that forgets the rule must not be able to write a
     * blank into the trail.
     *
     * @return array{handle: string, name: string}
     *
     * @throws \InvalidArgumentException when the name is not one
     */
    public function issue(string $name): array
    {
        $clean = $this->clean($name);

        if (mb_strlen($clean) < self::MIN_LENGTH) {
            throw new \InvalidArgumentException('A link visitor must give a name.');
        }

        return [
            'handle' => (string) Str::random(16),
            'name' => $clean,
        ];
    }

    /**
     * The cookie that carries it back.
     *
     * `httpOnly` — no page script has any reason to read it, and the less a
     * cross-site script can learn about who opened what, the better.
     */
    public function cookie(array $identity): Cookie
    {
        return cookie(
            self::COOKIE,
            (string) json_encode($identity),
            self::TTL_MINUTES,
            httpOnly: true,
        );
    }

    /**
     * How this visitor is written into an audit row.
     *
     * Always carries the word "visitor", because a self-asserted name sitting
     * unqualified beside a column of real accounts is a claim the trail cannot
     * support. A reader has to be able to tell at a glance which rows were
     * somebody signed in and which were somebody who typed a name into a box.
     */
    public function label(?array $identity): string
    {
        if ($identity === null) {
            return 'Link visitor';
        }

        return $identity['name'].' (link visitor)';
    }

    /** One line, no control characters, short enough to render in a trail row. */
    private function clean(string $value): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';

        return Str::limit(trim(preg_replace('/\s+/u', ' ', $value) ?? ''), 60, '');
    }
}
