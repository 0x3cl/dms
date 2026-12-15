import { computed, defineComponent } from 'vue';
import { fileKind } from '../utils/file-kinds';

/**
 * What kind of file a row's document actually is.
 *
 * A register row said what a document was *called*, what it was classified
 * as and what type it had been filed under, and nothing at all about the
 * thing somebody is about to open. The type is office vocabulary — a
 * "Certificate or Citation" is a spreadsheet as readily as a PDF — so a
 * reader deciding whether to click had no way to know whether a phone would
 * open it, whether it was editable here, or whether the preview would need
 * downloading. That is the first question asked of a file and it was the one
 * fact the row withheld.
 *
 * It names the **current** version, because that is what opening the
 * document now hands over: a replacement may change the format, and a badge
 * reporting the original would be describing bytes nobody is served any
 * more.
 *
 * Small, and a tone rather than a sentence: it repeats on every row, so what
 * is read down the column is the colour and the three or four letters, and
 * the full wording is a tooltip and the accessible name — the same trade the
 * level mark and the stats chips beside it make.
 */
export default defineComponent({
    name: 'FileTypeBadge',
    props: {
        extension: { type: String, default: '' },
        mimeType: { type: String, default: '' },
        /** The current version number, where there is more than one. */
        version: { type: Number, default: null },
    },
    setup(props) {
        const kind = computed(() => fileKind({ extension: props.extension, mimeType: props.mimeType }));

        const label = computed(() => {
            const ext = String(props.extension ?? '').replace(/^\./, '').toUpperCase();

            // An extensionless file is still a file: it keeps the generic
            // page and says "file" rather than showing an empty pill.
            return ext === '' ? 'File' : ext;
        });

        const described = computed(() => {
            const what = label.value === 'File' ? 'This document has no file extension' : `${label.value} file`;

            return props.version !== null && props.version > 1
                ? `${what} — current version ${props.version}`
                : what;
        });

        return { described, kind, label };
    },
    template: `
    <span
        class="inline-flex max-w-full shrink-0 items-center gap-1 rounded px-1.5 py-0.5 text-[10px] font-bold uppercase leading-4 tracking-wide"
        :class="kind.tone"
        :title="described"
        :aria-label="described">
        <i :class="kind.icon" aria-hidden="true"></i>{{ label }}
    </span>
`,
});
