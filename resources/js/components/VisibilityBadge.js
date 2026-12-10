import { computed, defineComponent } from 'vue';
import Badge from './Badge';

/**
 * A document's access level, as a badge.
 *
 * Three levels, matching `App\Enums\DocumentVisibility`:
 *
 * - **Public** — anyone holding the tracking code, and a link opens it without
 *   an account.
 * - **Private** — the uploader and the people tagged on it, plus anyone sent a
 *   link.
 * - **Confidential** — the uploader and the tagged people only. No link can be
 *   minted, and any link already issued stops working the moment a document is
 *   classified this way.
 *
 * The tone and the icon are derived here rather than passed in, so a badge
 * cannot be rendered with the wrong colour for its level by a caller that
 * forgot to update. They match `FileVisibility::tone()` level for level,
 * because the same word must not be two colours in one application.
 *
 * An unrecognised value falls back to the most restrictive appearance: a badge
 * that defaults to "Public" on a value it does not know is a badge that will
 * eventually describe a restricted document as open to everyone.
 */
const LEVELS = {
    public: { label: 'Public', tone: 'green', icon: 'fa-solid fa-globe' },
    private: { label: 'Private', tone: 'orange', icon: 'fa-solid fa-lock' },
    confidential: { label: 'Confidential', tone: 'red', icon: 'fa-solid fa-user-shield' },
};

export default defineComponent({
    name: 'VisibilityBadge',
    components: { Badge },
    props: {
        visibility: { type: String, required: true },
        /**
         * The mark alone, for a list that repeats it on every row.
         *
         * The word is not dropped, it moves — into the tooltip and into the
         * accessible name, exactly as `RowActions` does with a button's
         * label. A column of pills reading PUBLIC, PRIVATE, PUBLIC down a
         * register is a word nobody reads by the third row, where the colour
         * and the symbol are what the eye is actually using; the pill also
         * costs a line under every title to say one thing about it.
         *
         * The known cost is the one icons always carry: a touch device has no
         * hover, so this belongs where the symbol repeats and the colour is
         * the point — never as the only statement of a level on a page about
         * one document.
         */
        iconOnly: { type: Boolean, default: false },
        /**
         * With `icon-only`: the word slides out when the row is hovered.
         *
         * The tooltip is the honest form of this and it is slow, unstyled and
         * absent on a touch device, so a list that repeats the level on every
         * row can afford to say it in the row itself — on demand, so the
         * column stays a column of marks until somebody asks.
         *
         * It opens from an ancestor carrying `group/level`, which the caller
         * puts on the block the badge belongs to — the title and its line of
         * marks, never the row. Hanging it off the row was the obvious shape
         * and the wrong one: every row the pointer crossed widened its badge
         * and pushed that row's title sideways, so the register moved under
         * somebody reading it. The circle alone is a 28px target, which is
         * aiming at a full stop to read a word.
         *
         * The group is **named** for a second reason: an unnamed
         * `group-hover` answers to any ancestor carrying `group`, so it would
         * also fire from the row's three-dot button.
         */
        revealOnHover: { type: Boolean, default: false },
    },
    setup(props) {
        const level = computed(() => LEVELS[props.visibility] ?? LEVELS.confidential);

        return { level };
    },
    template: `
        <!--
            Expanded in place, so the word pushes this row's own title along
            and nothing else: the table is laid out with fixed columns, which is
            what stops one widened badge re-measuring the columns and sliding
            every other row's code, type and uploader sideways.
        -->
        <Badge v-if="iconOnly" :tone="level.tone" circle :title="level.label">
            <i :class="level.icon" aria-hidden="true"></i>
            <!--
                Width is animated as a max-width, because 'auto' is not a
                length and does not transition: the word is in the markup the
                whole time — which is also what keeps it the accessible name —
                and the ceiling it is allowed to occupy is what moves.
            -->
            <span
                v-if="revealOnHover"
                class="block max-w-0 overflow-hidden whitespace-nowrap opacity-0 transition-all duration-500 ease-out group-hover/level:ml-1.5 group-hover/level:max-w-[9rem] group-hover/level:opacity-100">{{ level.label }}</span>
            <span v-else class="sr-only">{{ level.label }}</span>
        </Badge>
        <Badge v-else :tone="level.tone">
            <i :class="level.icon" class="mr-1.5" aria-hidden="true"></i>{{ level.label }}
        </Badge>
    `,
});
