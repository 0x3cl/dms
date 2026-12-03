import { computed, defineComponent, ref, watch } from 'vue';
import ConfirmActionModal from './ConfirmActionModal';
import ConfirmationCodeField from './ConfirmationCodeField';
import { readableSize } from '../utils/file-rows';
import { csrfHeaders } from '../csrf';

/**
 * Deleting — one component, two dialogs, because the two acts are not alike.
 *
 * **Moving to trash is reversible, so it is an ordinary small confirmation.**
 * It states what goes with it and asks. It used to demand a typed four-digit
 * code in a max-w-3xl card, which made the reversible act heavier on screen
 * than almost anything else in the app and trained people to type a code
 * without reading the dialog it was guarding — the exact habit the code exists
 * to interrupt. Spending that friction on something Trash can undo leaves none
 * for the thing it cannot.
 *
 * **Erasing is permanent, so it keeps the code.** `ConfirmationCodeField` owns
 * it — issued by the server, held in the session, spent on use, and the purge
 * endpoint refuses a request whose code does not match. Four digits is not a
 * secret; what it defends against is the muscle memory that confirms a dialog
 * without reading it.
 *
 * **Both dialogs are the default width.** The permanent one used to opt into
 * `wide`, on the reasoning that it carries more than a sentence. It does not:
 * a line of prose, a short count and a four-digit field in a `max-w-3xl` card
 * is three small things adrift in a wide one, and the extra room pushed the
 * code away from the field it has to be typed into. Width is for a body that
 * is a layout; this is a question.
 *
 * **Both state the summary.** A folder delete is recursive, and "Delete
 * folder?" does not say that. The server counts the subtree — folders, files,
 * bytes — so the dialog can state the cost before it is paid rather than after,
 * and that is information the reader needs whether or not the act can be
 * undone.
 */
export default defineComponent({
    name: 'ConfirmDeleteModal',
    components: { ConfirmActionModal, ConfirmationCodeField },
    emits: ['close', 'confirm'],
    props: {
        open: { type: Boolean, default: false },
        /** 'delete' (to trash, reversible) or 'purge' (permanent). */
        purpose: { type: String, default: 'delete' },
        /** The rows being deleted: [{ kind, public_id, name }]. */
        items: { type: Array, default: () => [] },
        /** True while reading out of the trash, where the rows are soft-deleted. */
        trashed: { type: Boolean, default: false },
        processing: { type: Boolean, default: false },
        error: { type: String, default: '' },
    },
    setup(props, { emit }) {
        const typed = ref('');
        const codeValid = ref(false);
        const summary = ref(null);
        const loading = ref(false);
        const failed = ref('');

        /**
         * Ask the server what the delete would take.
         *
         * The count is a courtesy and may be absent — the code, which is the
         * part that must hold, is `ConfirmationCodeField`'s own business, so
         * a failure to count can never block or weaken the confirmation.
         */
        const prepare = async () => {
            loading.value = true;
            failed.value = '';
            summary.value = null;

            const payload = new URLSearchParams();
            props.items.forEach((item, index) => {
                payload.append(`items[${index}][kind]`, item.kind);
                payload.append(`items[${index}][public_id]`, item.public_id);
            });

            if (props.trashed) payload.append('trashed', '1');

            try {
                const response = await fetch(`/files/delete-preview?${payload.toString()}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });

                summary.value = response.ok ? await response.json() : null;
            } catch {
                summary.value = null;
            } finally {
                loading.value = false;
            }
        };

        watch(() => props.open, (open) => {
            if (open) {
                typed.value = '';
                codeValid.value = false;
                prepare();
            }
        });

        const permanent = computed(() => props.purpose === 'purge');
        // Only the irreversible one has anything to match. Trash is confirmed
        // by pressing the button, like every other reversible action here.
        const matches = computed(() => ! permanent.value || codeValid.value);
        const folderCount = computed(() => summary.value?.folders ?? 0);
        const fileCount = computed(() => summary.value?.files ?? 0);

        const title = computed(() => {
            if (permanent.value) return props.items.length > 1 ? 'Delete these permanently?' : 'Delete permanently?';

            return props.items.length > 1 ? 'Move these to trash?' : 'Move to trash?';
        });

        const message = computed(() => {
            const what = props.items.length === 1
                ? props.items[0].name
                : `${props.items.length} items`;

            /*
             * A tracked document goes off the register with its bytes.
             *
             * Deleting a file withdraws the document filed on it — one act,
             * one undo — and the person deleting a file from their own
             * storage is exactly the person who does not have the register in
             * mind. Named only for a deliberate filing: the automatic jacket
             * every upload carries is not something anybody filed, and a
             * sentence about the register on every delete is a sentence
             * nobody reads.
             */
            const filed = props.items.filter((item) => item.code);
            const register = filed.length === 0
                ? ''
                : (filed.length === 1
                    ? ` ${filed[0].code} comes off the register with it`
                    : ` ${filed.length} tracked documents come off the register with them`);

            return permanent.value
                ? `${what} will be erased, with its stored file${register ? `, and${register}` : ''}. This cannot be undone and nothing can bring it back.`
                : `${what} can be restored from Trash afterwards${register ? `, and${register}` : ''}.`;
        });

        return {
            codeValid, failed, fileCount, folderCount, loading, matches, message,
            permanent, readableSize, summary, title, typed,
        };
    },
    template: `
    <ConfirmActionModal
        :open="open"
        :processing="processing"
        :title="title"
        :message="message"
        :confirm-label="permanent ? 'Delete permanently' : 'Move to trash'"
        :confirm-disabled="!matches"
        tone="danger"
        :icon="permanent ? 'fa-solid fa-fire' : 'fa-solid fa-trash'"
        @close="$emit('close')"
        @confirm="$emit('confirm', typed)">
        <div class="space-y-3 text-left">
            <!-- What goes with it. Stated before the code, because the code is
                 only worth typing once you know what it confirms. -->
            <div v-if="summary && (folderCount > 0 || fileCount > 1)" class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3">
                <p class="text-xs font-bold uppercase tracking-[.12em] text-rose-700">
                    <i class="fa-solid fa-triangle-exclamation mr-1.5" aria-hidden="true"></i>Everything inside goes too
                </p>
                <p class="mt-1 text-sm text-rose-700">
                    <template v-if="folderCount">{{ folderCount }} folder{{ folderCount === 1 ? '' : 's' }} and </template>{{ fileCount }} file{{ fileCount === 1 ? '' : 's' }}<template v-if="summary.bytes"> · {{ readableSize(summary.bytes) }}</template>
                </p>
                <ul v-if="summary.names?.length" class="mt-1.5 space-y-0.5 text-xs text-rose-700">
                    <li v-for="name in summary.names" :key="name" class="truncate">· {{ name }}</li>
                    <li v-if="summary.more">· and {{ summary.more }} more</li>
                </ul>
            </div>

            <!-- Erasing cannot be undone, so it is confirmed against a code
                 the server issued and will spend. Trash is undone from the
                 Trash screen and asks for none. -->
            <ConfirmationCodeField
                v-if="permanent"
                v-model="typed"
                :active="open"
                purpose="purge"
                :error="error"
                @update:valid="codeValid = $event" />

            <p v-else-if="error" class="error">{{ error }}</p>
        </div>
    </ConfirmActionModal>
`,
});
