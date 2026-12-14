import { computed, defineComponent, reactive, watch } from 'vue';
import ConfirmActionModal from './ConfirmActionModal';

/**
 * Narrowing the document register.
 *
 * The same dialog the file manager and both audit trails use, for the reason
 * given there: a filter that reloads the page on every change is one reload
 * per decision, and a row of selects above a table pushes the table itself
 * below the fold. The draft lives here and only Apply navigates, so closing
 * with the X discards it.
 *
 * It holds exactly what `DocumentController::index()` reads, and is
 * deliberately not padded out with controls the server would ignore — a filter
 * that changes nothing is worse than a filter that is missing, because the
 * reader believes they have narrowed the list.
 *
 * **Three of its controls are about "what kind", and they are three different
 * questions rather than one spelled three ways.** `Type category` is how the
 * office arranges its type picker, `Document type` is what somebody filed the
 * document as, and `File type` is what the bytes actually are. The first two
 * are rows in `document_type_groups` and `document_types`; the third is
 * `App\Enums\FileCategory`, read off the file's extension. They disagree
 * routinely — a document filed as "Dataset or Spreadsheet" may hold a `.docx`
 * — which is exactly why answering "show me the spreadsheets" needs the third.
 *
 * The type is matched by **id**, not by name: a type is a row, so a filter
 * saved in somebody's bookmark survives that type being renamed.
 */
export default defineComponent({
    name: 'DocumentFilterModal',
    components: { ConfirmActionModal },
    emits: ['close', 'apply'],
    props: {
        open: { type: Boolean, default: false },
        /** The filters currently in the query string. */
        filters: { type: Object, required: true },
        /** The document types the register can be narrowed to. */
        types: { type: Array, default: () => [] },
        /** The type groups — the office's own categories. */
        groups: { type: Array, default: () => [] },
        /**
         * The kinds of file — spreadsheets, images and so on, from
         * `FileCategory`.
         *
         * Every kind, not the kinds this register happens to hold: it is the
         * same list the file manager's own filter offers, because the word
         * means the same thing in both and a vocabulary that changes with the
         * contents reads as a control that is broken.
         */
        categories: { type: Array, default: () => [] },
    },
    setup(props, { emit }) {
        const blank = {
            group: '',
            type: '',
            category: '',
            visibility: '',
            from: '',
            to: '',
            sort: 'created',
            direction: 'desc',
        };

        const draft = reactive({ ...blank });

        // Re-seeded every time it opens, so a cancelled edit cannot leak into
        // the next one.
        watch(() => props.open, (open) => {
            if (! open) return;

            Object.keys(blank).forEach((key) => {
                draft[key] = props.filters[key] ?? blank[key];
            });
        }, { immediate: true });

        /**
         * How many filters are actually narrowing the list.
         *
         * Counted from the *applied* filters rather than the draft, because
         * it is drawn on the button that opens this dialog — it has to say
         * what the table is showing, not what somebody is in the middle of
         * typing.
         */
        const active = computed(() => Object.keys(blank)
            .filter((key) => String(props.filters[key] ?? blank[key]) !== String(blank[key])).length);

        /*
         * Only the types in the chosen category are offered, and choosing a
         * category clears a type that is not in it. Leaving a stale type
         * selected would hand the server two filters that cannot both be
         * true and return nothing, which reads as "there are no documents"
         * rather than "those two choices disagree".
         */
        const typeOptions = computed(() => (draft.group
            ? props.types.filter((type) => String(type.group_id ?? '') === String(draft.group))
            : props.types));

        watch(() => draft.group, () => {
            if (draft.type && ! typeOptions.value.some((type) => String(type.id) === String(draft.type))) {
                draft.type = '';
            }
        });

        const visibilities = [
            { value: 'public', label: 'Public' },
            { value: 'private', label: 'Private' },
            { value: 'confidential', label: 'Confidential' },
        ];

        const sorts = [
            { value: 'created', label: 'Date filed' },
            { value: 'updated', label: 'Last updated' },
            { value: 'title', label: 'Title' },
            { value: 'code', label: 'Tracking code' },
        ];

        const apply = () => emit('apply', { ...draft });
        const reset = () => {
            Object.assign(draft, blank);
            emit('apply', { ...blank });
        };

        return { active, apply, draft, reset, sorts, typeOptions, visibilities };
    },
    template: `
    <ConfirmActionModal
        :open="open"
        title="Filter documents"
        message="Narrow the register, then apply. What you choose stays in the address bar, so the view can be bookmarked or sent to somebody."
        confirm-label="Apply filters"
        icon="fa-solid fa-filter"
        wider
        @close="$emit('close')"
        @confirm="apply">
        <template #default>
            <div class="space-y-4 text-left">
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <label class="block">
                        <span class="text-sm font-semibold text-slate-700">Type category</span>
                        <select v-model="draft.group" class="field">
                            <option value="">All categories</option>
                            <option v-for="group in groups" :key="group.id" :value="group.id">{{ group.name }}</option>
                        </select>
                    </label>
                    <label class="block">
                        <span class="text-sm font-semibold text-slate-700">Document type</span>
                        <select v-model="draft.type" class="field">
                            <option value="">All types</option>
                            <option v-for="type in typeOptions" :key="type.id" :value="type.id">{{ type.name }}</option>
                        </select>
                    </label>
                    <!--
                        What the **file** is, beside what the document was filed
                        as. The two disagree in practice and both answers are
                        wanted: a document filed under "Dataset or Spreadsheet"
                        may hold a Word file, so "show me the spreadsheets"
                        cannot be answered from the type without lying.

                        The whole vocabulary, matching the file manager's own
                        filter: an empty result is a complete answer, where a
                        dropdown holding one entry looks like a fault.
                    -->
                    <label v-if="categories.length" class="block">
                        <span class="text-sm font-semibold text-slate-700">File type</span>
                        <select v-model="draft.category" class="field">
                            <option value="">Any file type</option>
                            <option v-for="option in categories" :key="option.value" :value="option.value">{{ option.label }}</option>
                        </select>
                    </label>
                    <label class="block">
                        <span class="text-sm font-semibold text-slate-700">Visibility</span>
                        <select v-model="draft.visibility" class="field">
                            <option value="">Any visibility</option>
                            <option v-for="option in visibilities" :key="option.value" :value="option.value">{{ option.label }}</option>
                        </select>
                    </label>
                    <label class="block">
                        <span class="text-sm font-semibold text-slate-700">Filed from</span>
                        <input v-model="draft.from" type="date" class="field" />
                    </label>
                    <label class="block">
                        <span class="text-sm font-semibold text-slate-700">Filed until</span>
                        <input v-model="draft.to" type="date" class="field" />
                    </label>
                    <label class="block">
                        <span class="text-sm font-semibold text-slate-700">Sort by</span>
                        <select v-model="draft.sort" class="field">
                            <option v-for="option in sorts" :key="option.value" :value="option.value">{{ option.label }}</option>
                        </select>
                    </label>
                    <label class="block">
                        <span class="text-sm font-semibold text-slate-700">Order</span>
                        <select v-model="draft.direction" class="field">
                            <option value="desc">Newest or Z to A first</option>
                            <option value="asc">Oldest or A to Z first</option>
                        </select>
                    </label>
                </div>

            </div>
        </template>

        <template v-if="active" #actions>
            <button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-xs font-bold uppercase tracking-wide text-slate-700 transition hover:bg-slate-50" @click="reset">
                <i class="fa-solid fa-rotate-left mr-1.5" aria-hidden="true"></i>Clear filters
            </button>
        </template>
    </ConfirmActionModal>
`,
});
