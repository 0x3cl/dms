<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Generated faces, served from this origin and drawn once.
 *
 * Every account has a face without anybody choosing one, and where there is no
 * uploaded photo that face is a DiceBear rendering of the person's seed. The
 * browser used to fetch each one straight from `api.dicebear.com`, which is
 * the arrangement this controller exists to end — and the reasons are the same
 * ones that put `docx-preview` and SheetJS in the browser rather than asking
 * Microsoft to render a spreadsheet.
 *
 * **A list of staff was thirty cross-origin requests.** One per face, on every
 * navigation, to a host the browser opens a fresh TLS connection to and then
 * queues against its own per-host limit. On a good line that is a visible
 * stagger; on an office LAN with no route out it is thirty requests that hang
 * until they time out, and the page shows empty circles for as long as that
 * takes. Nothing about the faces had changed in between — they are a pure
 * function of a seed — so the requests were re-asking a question already
 * answered.
 *
 * So the seed is resolved **here**, once, and kept: the first request for a
 * seed fetches the drawing, writes it to the local disk and serves it with a
 * year of cache headers; every request after that is a local file read, and
 * every request after *that* is the browser's own cache. A page of thirty
 * faces makes thirty same-origin requests the first time anybody opens it and
 * none at all afterwards.
 *
 * Three consequences are the point rather than side effects.
 *
 * **It works with no way out of the building.** A deployment with no internet
 * renders initials — drawn here, as an SVG, rather than left to the browser to
 * fail into — and keeps working. The old arrangement made a third party a
 * dependency of every page that lists people.
 *
 * **It discloses less, not more.** The seed is a name at worst, and it used to
 * leave every reader's browser on every page view, which also told DiceBear
 * who was looking and from where. Now it leaves this server once per distinct
 * seed, with no reader's address attached.
 *
 * **A failure is never cached.** An unreachable DiceBear must not write an
 * initials drawing into the cache under that seed, or the face would stay
 * initials for a year after the line came back. The fallback is served and
 * marked as uncacheable; the next request tries again.
 */
class AvatarController extends Controller
{
    /** DiceBear's HTTP API. Pinned, as `resources/js/avatar.js` pins it. */
    private const DICEBEAR = 'https://api.dicebear.com/10.x/voxel-art/svg';

    /** DiceBear's Close Up preset for this style, which is a scale and nothing else. */
    private const SCALE = '1.25';

    /**
     * The two skin tones a generated face may be drawn in.
     *
     * The same pair as `resources/js/avatar.js`, and for the same reason: left
     * to its whole palette the style draws green and lilac staff, and its
     * darkest tones lose the drawn features at the size these are rendered at.
     * Comma-separated, which is what makes the choice seed-derived rather than
     * fixed — and appended raw, because encoding the comma makes DiceBear read
     * the pair as one unknown colour.
     */
    private const SKIN_TONES = 'f5d0b0,c68642';

    /** Where drawings are kept. Derived, so it is safe to delete. */
    private const CACHE_DIR = 'avatars';

    /** How long the server will wait for a drawing before falling back. */
    private const TIMEOUT_SECONDS = 4;

    public function show(Request $request): Response
    {
        $validated = $request->validate([
            // A seed is a name at worst. Bounded because it is a cache key,
            // and a cache key somebody can make arbitrarily long is a way to
            // fill a disk.
            'seed' => ['required', 'string', 'max:120'],
        ]);

        $seed = $validated['seed'];
        $path = self::CACHE_DIR.'/'.sha1($seed).'.svg';
        $disk = Storage::disk('local');

        if ($disk->exists($path)) {
            return $this->svg((string) $disk->get($path), cacheable: true);
        }

        $svg = $this->draw($seed);

        if ($svg === null) {
            // Served, never stored: see the class comment. An outage must not
            // freeze a face as initials once it is over.
            return $this->svg($this->initials($seed), cacheable: false);
        }

        $disk->put($path, $svg);

        return $this->svg($svg, cacheable: true);
    }

    /** Ask DiceBear for this seed's face, or give up quietly. */
    private function draw(string $seed): ?string
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->get(self::DICEBEAR.'?'.http_build_query([
                    'seed' => $seed,
                    'scale' => self::SCALE,
                ]).'&skinColor='.self::SKIN_TONES);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $body = $response->body();

        // A reply that is not a drawing is not a drawing, whatever its status
        // code — an error page cached under a seed would be a permanent one.
        return str_contains($body, '<svg') ? $body : null;
    }

    /**
     * The fallback face: the person's initials, drawn here.
     *
     * Deliberately not left to the browser. `UserAvatar` does fall back to
     * initials when an image fails to load, but that fallback only fires once
     * the request has finished failing — which on a dead line is after the
     * timeout, and an empty circle for four seconds is the thing being fixed.
     */
    private function initials(string $seed): string
    {
        $words = preg_split('/\s+/', trim($seed), -1, PREG_SPLIT_NO_EMPTY) ?: ['?'];
        $letters = count($words) > 1
            ? mb_substr($words[0], 0, 1).mb_substr(end($words), 0, 1)
            : mb_substr($words[0], 0, 2);

        $text = htmlspecialchars(mb_strtoupper($letters), ENT_QUOTES | ENT_XML1);

        return <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100" role="img">
                <rect width="100" height="100" fill="#e0f2fe" />
                <text x="50" y="50" fill="#07559e" font-family="system-ui, sans-serif" font-size="42"
                      font-weight="700" text-anchor="middle" dominant-baseline="central">{$text}</text>
            </svg>
            SVG;
    }

    /**
     * A drawing, with the right cache headers.
     *
     * Immutable for a year where it is real, because a seed's face cannot
     * change — that is the whole property this controller rests on. `no-store`
     * for a fallback, so the browser asks again rather than holding initials
     * for a year.
     */
    private function svg(string $svg, bool $cacheable): Response
    {
        return response($svg, 200, [
            'Content-Type' => 'image/svg+xml',
            'Cache-Control' => $cacheable
                ? 'public, max-age=31536000, immutable'
                : 'no-store',
            // No sniffing, and no script: this is served from our own origin,
            // so an SVG rendered here would run against it. These are the two
            // headers that keep a drawing a drawing.
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'",
        ]);
    }
}
