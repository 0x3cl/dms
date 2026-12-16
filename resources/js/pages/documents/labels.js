import { Head, Link } from '@inertiajs/vue3';
import { defineComponent, onMounted } from 'vue';

/**
 * A sheet of QR labels, for a printer.
 *
 * It is a **standalone page** rather than a card inside `AdminShell`, which
 * is the same decision the document editor makes and for a related reason: a
 * sidebar, a header and a breadcrumb are the right frame for a screen
 * somebody is reading on the way somewhere else, and the wrong one for a
 * screen whose entire output is a piece of paper. Here it is worse than
 * clutter — browsers print what is on the page, so the shell would be the
 * first thing through the printer.
 *
 * Three decisions about the paper itself.
 *
 * **The grid is sized in inches, not in rem.** A label is cut out and stuck
 * on a folder, so its size is a physical fact; `rem` follows a root font size
 * the reader may have changed, which would silently resize every label on the
 * sheet. 2.5in square is a comfortable scanning target at arm's length and
 * tiles three to a row on both Letter and A4 with an inch of margin.
 *
 * **Every label states its own terms.** A mixed batch is the normal case, and
 * "scanning this opens the file for anyone" is true of a public document and
 * false of the next row. One sentence across the top would be wrong about
 * half of them — which is the most expensive kind of wrong on something that
 * gets stuck to a folder and photographed.
 *
 * **A label is never split across a page.** `break-inside: avoid` on each
 * cell, because a QR symbol cut in half by a page break is not a degraded
 * label, it is a blank one, and the failure is invisible until somebody
 * points a phone at it.
 *
 * The print dialog is not opened automatically. A sheet somebody wanted to
 * check first — the right batch, the right terms — must not go to paper
 * because a page loaded.
 */
export default defineComponent({
    name: 'DocumentLabels',
    components: { Head, Link },
    props: {
        labels: { type: Array, required: true },
        /** Codes asked for and not drawn: documents this account does not own. */
        skipped: { type: Number, default: 0 },
    },
    setup() {
        // The styles live in a tag this page owns rather than in app.css: they
        // describe one sheet of paper and nothing else on the site prints.
        onMounted(() => { document.title = 'QR labels'; });

        return { print: () => window.print() };
    },
    template: `
    <Head title="QR labels" />
    <div class="min-h-screen bg-slate-100 py-8 print:bg-white print:py-0">
        <style>
            @media print {
                .no-print { display: none !important; }
                @page { margin: 0.5in; }
                body { background: #fff; }
            }
            .label-cell { break-inside: avoid; page-break-inside: avoid; }
        </style>

        <div class="no-print mx-auto mb-6 flex max-w-4xl flex-wrap items-center justify-between gap-4 px-4">
            <div>
                <h1 class="text-xl font-bold uppercase tracking-wide text-slate-900">{{ labels.length }} label{{ labels.length === 1 ? '' : 's' }}</h1>
                <p class="mt-1 text-sm text-slate-500">
                    Check the batch, then print. Cut along the borders and attach each label to its document.
                    <span v-if="skipped" class="font-semibold text-amber-700">{{ skipped }} of the documents you chose are not yours to label, and were left out.</span>
                </p>
            </div>
            <div class="flex gap-2">
                <Link href="/documents" class="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-bold text-slate-700 transition hover:bg-slate-50">
                    <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>Back to documents
                </Link>
                <button type="button" class="inline-flex items-center gap-2 rounded-lg bg-[#00aeef] px-4 py-2 text-sm font-bold text-white transition hover:bg-[#009bd8]" @click="print">
                    <i class="fa-solid fa-print" aria-hidden="true"></i>Print
                </button>
            </div>
        </div>

        <div class="mx-auto max-w-4xl bg-white p-6 shadow-sm print:max-w-none print:p-0 print:shadow-none">
            <div class="grid grid-cols-[repeat(auto-fill,minmax(2.5in,1fr))] gap-3">
                <div v-for="label in labels" :key="label.code" class="label-cell flex flex-col items-center gap-2 rounded border border-dashed border-slate-300 p-3 text-center">
                    <div class="h-[1.9in] w-[1.9in]" v-html="label.svg"></div>
                    <p class="w-full break-words text-[11px] font-bold tracking-wide text-slate-900">{{ label.code }}</p>
                    <p class="line-clamp-2 w-full break-words text-[10px] text-slate-600">{{ label.title }}</p>
                    <p class="text-[9px] font-semibold uppercase tracking-wide" :class="label.opensWithoutAccount ? 'text-amber-700' : 'text-slate-400'">
                        {{ label.opensWithoutAccount ? 'Opens without an account' : label.visibilityLabel + ' — sign-in required' }}
                    </p>
                </div>
            </div>
            <p v-if="!labels.length" class="py-16 text-center text-sm text-slate-500">None of the documents you chose are yours to label.</p>
        </div>
    </div>
`,
});
