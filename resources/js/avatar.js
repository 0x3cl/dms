/**
 * A face for every account.
 *
 * Three answers, in order: the photo the person uploaded, a generated avatar
 * from the seed they picked, or a generated avatar from their name. The third
 * is why nobody has to do anything — an account has a recognisable face from
 * the moment it is created.
 *
 * Generated faces come from DiceBear's `voxel-art` style, framed close up
 * (`scale=1.25`, which is what DiceBear's own Close Up preset sets), and drawn
 * in one of two skin tones. The style, the framing and the palette live here
 * and nowhere else: `users.avatar_seed` stores a *seed*, never a URL, so
 * changing any of them is a change to this file rather than a rewrite of every
 * row.
 *
 * **Two skin tones, not the style's whole palette.** Left to itself the style
 * draws a face in any of its colours, which produced green and lilac staff in
 * a directory of real people — a face nobody recognises as a face is worse
 * than initials. The seed still decides which of the two a person gets, so an
 * avatar is as stable and as distinguishable as it was.
 *
 * Two things to know before touching it.
 *
 * **The seed is the identity.** The same seed always renders the same face, so
 * a person's avatar is stable across every screen and across sessions, and two
 * people are near-certain to differ. Falling back to the name means a renamed
 * account gets a new face, which is exactly why the picker stores a seed
 * instead of relying on the name.
 *
 * **The drawing is fetched from this server, not from DiceBear.** It used to
 * be the browser's own request, once per face per page view, which on a list
 * of thirty staff was thirty cross-origin requests queued behind one host —
 * a visible stagger on a good line, and thirty requests hanging until they
 * time out on an office LAN with no route out. A face is a pure function of a
 * seed, so asking repeatedly was re-asking a question already answered:
 * `AvatarController` resolves a seed once, keeps the drawing, and serves it
 * with a year of cache headers. The style, the framing and the palette are
 * stated there as well as here, because that is where the drawing is now
 * obtained — change one and change the other.
 *
 * It is still allowed to fail: `UserAvatar` shows initials behind every image
 * so a slow or broken one is never an empty circle, and the server draws
 * initials of its own when it cannot reach DiceBear at all.
 */

/**
 * Our own endpoint, which resolves and caches the drawing.
 *
 * A path rather than DiceBear's URL, so a face is same-origin, cacheable by
 * the browser and reachable on an installation with no internet.
 */
const AVATARS = '/avatars/face.svg';

/** The seed an account's generated avatar is drawn from. */
export function avatarSeed(person) {
    const seed = person?.avatar_seed ?? '';

    if (seed !== '') return seed;

    // A name is a perfectly good seed and needs no storing. An account with
    // neither still gets a face rather than a blank.
    return (person?.name ?? '').trim() || 'DocTrack';
}

/**
 * The URL of a generated avatar for this seed.
 *
 * The seed is the only parameter. The scale and the palette moved to the
 * server with the fetch — a face is addressed by what makes it that face, so
 * two pages cannot ask for the same person at different framings and get two
 * cache entries.
 */
export function generatedAvatarUrl(seed) {
    return `${AVATARS}?${new URLSearchParams({ seed }).toString()}`;
}

/**
 * What to render for this person: their uploaded photo if they have one,
 * otherwise a generated face.
 *
 * `person` is any payload carrying `{ name, profile_image, avatar_seed }`,
 * which is the shape every controller that lists people already sends.
 */
export function avatarUrl(person) {
    if (person?.profile_image) return `/storage/${person.profile_image}`;

    return generatedAvatarUrl(avatarSeed(person));
}

/**
 * A spread of seeds to choose between, stable for one person.
 *
 * Their name first, so the default they already have is the first option and
 * choosing it is a no-op rather than a surprise. The rest are the name with a
 * suffix, which keeps the whole set reproducible: reopening the picker offers
 * the same faces in the same order, so "the third one" stays the third one.
 */
export function avatarChoices(name, count = 11) {
    const base = (name ?? '').trim() || 'DocTrack';

    return [base, ...Array.from({ length: count }, (_, index) => `${base}-${index + 1}`)];
}
