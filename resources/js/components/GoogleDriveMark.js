import { defineComponent } from 'vue';

/**
 * The Google Drive logo, in Google's own colours.
 *
 * Font Awesome's `fa-brands fa-google-drive` draws the same triangle as a
 * **single glyph**, which means it takes the colour of whatever it sits in —
 * so on this page it was emerald inside the badge that says an archive is on
 * Drive, sky while one is copying, and amber when a day is part-copied. A
 * mark that changes colour to say something else is not the Drive logo any
 * more; it is a triangle. And a Drive logo is one of the few things on this
 * page somebody recognises before they have read anything, which is exactly
 * what an "is my database safely off this server" glance needs.
 *
 * Inline rather than an `<img>`: it is drawn at icon size beside text, where
 * a second request that arrives a moment late is a badge that visibly
 * assembles itself. It also costs no network at all on an installation with
 * no route out, which is the same reasoning that moved avatar rendering and
 * the Office preview onto this server.
 *
 * Sized by the class it is given, like an icon, so a caller decides.
 */
export default defineComponent({
    name: 'GoogleDriveMark',
    props: {
        /** The accessible name. Empty where the text beside it already says it. */
        label: { type: String, default: '' },
    },
    template: `
    <svg
        viewBox="0 0 87.3 78"
        class="inline-block h-[1em] w-[1em] shrink-0"
        :role="label ? 'img' : 'presentation'"
        :aria-hidden="label ? null : 'true'"
        focusable="false">
        <title v-if="label">{{ label }}</title>
        <path d="m6.6 66.85 3.85 6.65c.8 1.4 1.95 2.5 3.3 3.3l13.75-23.8h-27.5c0 1.55.4 3.1 1.2 4.5z" fill="#0066da" />
        <path d="m43.65 25-13.75-23.8c-1.35.8-2.5 1.9-3.3 3.3l-25.4 44a9.06 9.06 0 0 0-1.2 4.5h27.5z" fill="#00ac47" />
        <path d="m73.55 76.8c1.35-.8 2.5-1.9 3.3-3.3l1.6-2.75 7.65-13.25c.8-1.4 1.2-2.95 1.2-4.5h-27.502l5.852 11.5z" fill="#ea4335" />
        <path d="m43.65 25 13.75-23.8c-1.35-.8-2.9-1.2-4.5-1.2h-18.5c-1.6 0-3.15.45-4.5 1.2z" fill="#00832d" />
        <path d="m59.8 53h-32.3l-13.75 23.8c1.35.8 2.9 1.2 4.5 1.2h50.8c1.6 0 3.15-.45 4.5-1.2z" fill="#2684fc" />
        <path d="m73.4 26.5-12.7-22c-.8-1.4-1.95-2.5-3.3-3.3l-13.75 23.8 16.15 28h27.45c0-1.55-.4-3.1-1.2-4.5z" fill="#ffba00" />
    </svg>
`,
});
