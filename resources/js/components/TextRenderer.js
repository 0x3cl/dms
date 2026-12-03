import { defineComponent, onBeforeUnmount, ref, watch } from 'vue';

/**
 * Plain text and Markdown, drawn in this browser from our own stream.
 *
 * These had no preview at all: `FilePreview::modeFor()` tested the `image/`,
 * `video/` and `audio/` MIME prefixes and never `text/`, so the one family
 * every browser has been able to render since the beginning fell through to
 * "no in-browser preview — open it in the application it belongs to", which
 * for a `.txt` is a sentence with no application in it.
 *
 * Three decisions, and each is narrower than the obvious version.
 *
 * **It is text, never markup.** Markdown is shown as what it is rather than
 * rendered, which is not a simplification pending a parser — rendering it
 * means a parser *and* a sanitiser, and a defence that has to be correct to be
 * safe. Interpolating into a `<pre>` makes escaping a property of the
 * mechanism, which is the same reason `OfficeRenderer` stopped inserting a
 * spreadsheet as markup. Somebody reading a `.md` in a document register wants
 * to see the file; somebody who wants it formatted has a tool for that.
 *
 * **It is read as a stream and stopped at a ceiling**, rather than gated
 * before it starts the way a Word document is. A log or an export is routinely
 * enormous and routinely only interesting at the top, so the useful answer is
 * the beginning of it now — not a dialog asking whether 60 MB is acceptable,
 * which is a question about the transfer and not about what they came for. The
 * transfer is cancelled at the ceiling, so the rest is never fetched, and the
 * footer says plainly that there is more and where to get it.
 *
 * **A decode failure is shown, not thrown.** `TextDecoder` is non-fatal here,
 * so bytes that are not UTF-8 come through as replacement characters rather
 * than as an exception — a file that is not really text then *looks* like a
 * file that is not really text, which is the honest outcome and the one that
 * tells somebody something.
 *
 * The ticket discipline is `OfficeRenderer`'s, for the same reason: the modal
 * has next/previous arrows, so a transfer can still be in flight when the
 * person has moved on, and a stale read must neither render over the new file
 * nor keep the connection open.
 */

/** How much of a file is drawn. Past this it is a download, not a preview. */
const CEILING = 2 * 1024 * 1024;

const readableSize = (bytes) => {
    if (! bytes) return '';

    const units = ['B', 'KB', 'MB', 'GB'];
    let value = bytes;
    let unit = 0;

    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit += 1;
    }

    return `${value >= 10 || unit === 0 ? Math.round(value) : value.toFixed(1)} ${units[unit]}`;
};

export default defineComponent({
    name: 'TextRenderer',
    props: {
        /** `files.stream?disposition=inline` for these bytes. */
        src: { type: String, required: true },
        name: { type: String, default: '' },
        /** The descriptor's `size`, in bytes — what the footer compares against. */
        size: { type: Number, default: 0 },
        downloadUrl: { type: String, default: null },
    },
    setup(props) {
        const body = ref('');
        const loading = ref(false);
        const failed = ref('');
        const truncated = ref(false);

        let ticket = 0;

        const render = async () => {
            const mine = ++ticket;

            body.value = '';
            failed.value = '';
            truncated.value = false;
            loading.value = true;

            try {
                const response = await fetch(props.src, { credentials: 'same-origin' });

                if (! response.ok) throw new Error(String(response.status));

                /*
                 * `stream: true` across chunks, because a multi-byte
                 * character can be split across a chunk boundary — decoding
                 * each chunk independently turns one character into two
                 * replacement marks at every boundary, which on a UTF-8 file
                 * with accents is visible corruption in the preview of a file
                 * that is perfectly fine.
                 */
                const decoder = new TextDecoder('utf-8', { fatal: false });

                if (! response.body) {
                    const whole = new Uint8Array(await response.arrayBuffer());

                    if (mine !== ticket) return;

                    truncated.value = whole.length > CEILING;
                    body.value = decoder.decode(whole.slice(0, CEILING));
                    loading.value = false;

                    return;
                }

                const reader = response.body.getReader();
                let text = '';
                let read = 0;

                for (;;) {
                    const { done, value } = await reader.read();

                    if (done) break;

                    if (mine !== ticket) {
                        reader.cancel().catch(() => {});

                        return;
                    }

                    const room = CEILING - read;

                    if (value.length >= room) {
                        text += decoder.decode(value.slice(0, room));
                        truncated.value = true;
                        // Nothing past the ceiling is wanted, so nothing past
                        // it is fetched: the connection ends here rather than
                        // pulling down a gigabyte to throw it away.
                        reader.cancel().catch(() => {});
                        break;
                    }

                    text += decoder.decode(value, { stream: true });
                    read += value.length;
                }

                if (mine !== ticket) return;

                body.value = text;
                loading.value = false;
            } catch (error) {
                if (mine !== ticket) return;

                failed.value = 'This file could not be read. Download it to open it.';
                loading.value = false;
            }
        };

        watch(() => props.src, render, { immediate: true });

        onBeforeUnmount(() => { ticket += 1; });

        return { body, ceilingLabel: readableSize(CEILING), failed, loading, truncated };
    },
    template: `
    <div class="relative flex min-h-0 flex-1 flex-col bg-[#ffffff]">
        <div v-if="loading" class="absolute inset-0 z-10 flex items-center justify-center bg-[#ffffff] px-6 text-center" aria-busy="true">
            <p class="flex items-center gap-3 text-sm font-semibold text-slate-500">
                <i class="fa-solid fa-circle-notch fa-spin" aria-hidden="true"></i>Reading {{ name }}…
            </p>
        </div>

        <p v-else-if="failed" class="flex min-h-0 flex-1 items-center justify-center px-6 text-center text-sm font-semibold text-rose-600">{{ failed }}</p>

        <template v-else>
            <!-- An empty file is a fact about the file, and a blank panel
                 reads as a preview that failed. -->
            <p v-if="body === ''" class="flex min-h-0 flex-1 items-center justify-center px-6 text-center text-sm font-semibold text-slate-500">This file is empty.</p>

            <!-- Interpolated, never inserted: nothing from the file is ever
                 markup, so escaping is a property of the mechanism rather
                 than a pass over the output. -->
            <div v-else class="min-h-0 flex-1 overflow-auto px-4 py-6 sm:px-8">
                <pre class="whitespace-pre-wrap break-words font-mono text-[13px] leading-relaxed text-slate-800">{{ body }}</pre>
            </div>

            <div v-if="truncated" class="shrink-0 border-t border-slate-200 px-4 py-3 text-center text-xs font-semibold text-slate-500 sm:px-8">
                Showing the first {{ ceilingLabel }} of {{ name }}.
                <a v-if="downloadUrl" :href="downloadUrl" class="text-[#07559e] hover:underline">Download it</a>
                <span v-else>Download it</span>
                to read the rest.
            </div>
        </template>
    </div>
`,
});
