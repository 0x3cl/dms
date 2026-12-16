import { computed, defineComponent, ref } from 'vue';
import { readableSize } from '../utils/file-rows';

/**
 * One account's storage, split by kind.
 *
 * A donut is the deprioritised answer to a part-to-whole question and it is
 * the right one *here*, because of what sits beside it: the card already
 * lists every kind with its name, its file count and its size, so the ring
 * is not carrying any figure the reader has to read off it. It answers the
 * one thing the list is bad at — how much of the whole each kind is — at a
 * glance, and nothing else depends on it.
 *
 * Three decisions are load-bearing.
 *
 * **Identity is never colour alone.** Every wedge is named on the list row
 * that carries its swatch, and the hovered wedge states its own name, size
 * and share. A legend read by matching colours is exactly the failure a ring
 * of six hues produces for a colour-blind reader.
 *
 * **A wedge's hue comes from the kind, not from its size.** The slot is
 * decided on the server (`DashboardController::CHART_SLOTS`) and the wedges
 * are drawn in slot order, so the ring's adjacent pairs are the pairs the
 * palette was validated on — and uploading one large video cannot repaint
 * everything else.
 *
 * **The arcs are strokes on one circle, not filled paths.** A filled wedge
 * meets its neighbours at the centre, where a 2px separator cannot exist; a
 * stroked arc has a constant width, so the gap is a constant too and the
 * ring reads as separate parts rather than as a smear.
 */

const RADIUS = 56;
const CIRCUMFERENCE = 2 * Math.PI * RADIUS;

// The surface gap between two wedges, in user units. Two parts of one whole
// have to be told apart where they meet, and a hairline of the card's own
// colour is what does that without adding a line nobody meant as data.
const GAP = 3;

export default defineComponent({
    name: 'StorageDonut',
    props: {
        /** `[{ kind, label, slot, bytes, files }]`, any order. */
        kinds: { type: Array, required: true },
    },
    setup(props) {
        const hovered = ref(null);

        const total = computed(
            () => props.kinds.reduce((sum, one) => sum + one.bytes, 0),
        );

        /*
         * Folded by slot and drawn in slot order.
         *
         * Three kinds share the last slot, so two of them must become one
         * wedge rather than two wedges of one colour — which would read as a
         * rendering fault. The folded wedge is named for what it is, and the
         * list below still states all three separately.
         */
        const wedges = computed(() => {
            if (total.value === 0) return [];

            const bySlot = new Map();

            for (const kind of props.kinds) {
                const slot = kind.slot ?? 6;
                const held = bySlot.get(slot);

                if (held) {
                    held.bytes += kind.bytes;
                    held.files += kind.files;
                    held.names.push(kind.label);
                } else {
                    bySlot.set(slot, {
                        slot,
                        bytes: kind.bytes,
                        files: kind.files,
                        names: [kind.label],
                    });
                }
            }

            let offset = 0;

            return [...bySlot.values()]
                .sort((a, b) => a.slot - b.slot)
                .map((one) => {
                    const share = one.bytes / total.value;
                    const length = share * CIRCUMFERENCE;
                    const start = offset;

                    offset += length;

                    return {
                        ...one,
                        label: one.names.length === 1 ? one.names[0] : one.names.join(', '),
                        share,
                        percent: Math.round(share * 100),
                        size: readableSize(one.bytes),
                        // The gap is taken off the wedge rather than added
                        // between them, so the ring still closes. A wedge
                        // thinner than the gap keeps a sliver instead of
                        // inverting into a negative dash.
                        dash: `${Math.max(1, length - GAP)} ${CIRCUMFERENCE - Math.max(1, length - GAP)}`,
                        offset: -start,
                    };
                });
        });

        // What the middle says. The hovered wedge when there is one, because
        // a tooltip floating over a ring this small covers the thing it is
        // describing; the total otherwise, which is the figure the card is
        // headed with.
        const centre = computed(() => {
            const one = hovered.value === null
                ? null
                : wedges.value.find((wedge) => wedge.slot === hovered.value);

            return one
                ? { title: one.size, note: one.percent + '% · ' + one.label }
                : { title: readableSize(total.value), note: 'In total' };
        });

        return { centre, hovered, RADIUS, wedges };
    },
    template: `
    <div v-if="wedges.length" class="flex items-center justify-center py-2">
        <div class="relative">
            <svg viewBox="0 0 140 140" class="h-52 w-52 -rotate-90" role="img" aria-label="Storage used, by kind of file">
                <!-- The track. A ring with one wedge in it still reads as a
                     ring rather than as a stray arc. -->
                <circle cx="70" cy="70" :r="RADIUS" fill="none" stroke="currentColor" class="text-slate-100" stroke-width="18" />
                <circle
                    v-for="wedge in wedges"
                    :key="wedge.slot"
                    cx="70"
                    cy="70"
                    :r="RADIUS"
                    fill="none"
                    :stroke="'var(--chart-' + wedge.slot + ')'"
                    :stroke-width="hovered === wedge.slot ? 22 : 18"
                    :stroke-dasharray="wedge.dash"
                    :stroke-dashoffset="wedge.offset"
                    class="cursor-default transition-[stroke-width] duration-150"
                    @mouseenter="hovered = wedge.slot"
                    @mouseleave="hovered = null">
                    <title>{{ wedge.label }} — {{ wedge.size }}, {{ wedge.percent }}%</title>
                </circle>
            </svg>
            <!-- The figure in the middle, in the system's text ink and never
                 in a series colour: a coloured number reads as a label for
                 one wedge rather than as the whole.
                 The box is the square inscribed in the ring's hole rather
                 than the ring's own bounding box with padding: a square
                 inset by a fixed amount overhangs the hole at the corners,
                 which is where "44% - DOCUMENTS" came to sit on top of a
                 wedge. The hole's radius is RADIUS less half the stroke,
                 so the inscribed square's half-side is that over root two —
                 26% in from each edge. -->
            <div class="pointer-events-none absolute inset-[26%] flex flex-col items-center justify-center text-center">
                <span class="text-lg font-bold tabular-nums text-slate-900">{{ centre.title }}</span>
                <span class="mt-0.5 line-clamp-2 text-[11px] font-semibold uppercase tracking-wide text-slate-500">{{ centre.note }}</span>
            </div>
        </div>
    </div>
`,
});
