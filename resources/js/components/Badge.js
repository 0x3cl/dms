import { defineComponent } from 'vue';

const TONE_CLASSES = {
    slate: 'bg-slate-100 text-slate-600',
    sky: 'bg-sky-100 text-[#07559e]',
    emerald: 'bg-emerald-100 text-emerald-700',
    rose: 'bg-rose-100 text-rose-700',
    amber: 'bg-amber-100 text-amber-700',

    /*
     * The three access levels, and the only reason they are separate tones
     * from emerald/rose/amber above: a traffic light is read without being
     * read — green is open, orange is restricted, red is closed — and the
     * office asked for exactly that. Keeping them distinct also means
     * recolouring a level never recolours an unrelated status pill.
     */
    green: 'bg-green-100 text-green-700',
    orange: 'bg-orange-100 text-orange-700',
    red: 'bg-red-100 text-red-700',
};

/**
 * Shared status/type pill, replacing ad hoc `rounded-full px-3 py-1` spans.
 *
 * The tone is chosen by whoever knows what the value means — FileVisibility and
 * the file-manager's access badge both resolve it server-side or in
 * utils/file-rows.js, so one value cannot be amber on one screen and rose on
 * the next.
 */
export default defineComponent({
    name: 'Badge',
    props: {
        tone: { type: String, default: 'slate' },
        /**
         * The mark alone, in a circle, for a pill carrying only an icon.
         *
         * The padding is swapped here rather than overridden by the caller: a
         * class sent in from outside wins or loses by where it lands in the
         * stylesheet rather than by what it means, so the one component that
         * owns this shape is the one that has to state it. 1.75rem is the
         * height the pill already resolves to (`py-1` over `leading-5`), and
         * it is a *minimum* width rather than a fixed one: an icon alone sits
         * in a circle, and anything the caller reveals beside it widens the
         * pill instead of being clipped by it.
         */
        circle: { type: Boolean, default: false },
    },
    computed: {
        toneClass() {
            return TONE_CLASSES[this.tone] ?? TONE_CLASSES.slate;
        },
    },
    template: `
        <span
            class="inline-flex items-center whitespace-nowrap rounded-full text-xs font-bold leading-5 uppercase"
            :class="[toneClass, circle ? 'h-7 min-w-7 shrink-0 justify-center px-1.5' : 'px-3 py-1']">
            <slot />
        </span>
    `,
});
