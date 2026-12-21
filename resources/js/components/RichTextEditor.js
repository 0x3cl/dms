import { computed, defineComponent, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { csrfHeaders } from '../csrf';
import { pushToast } from './ToastStack';

/**
 * The writing surface of the document editor.
 *
 * ## Why `contenteditable` and `execCommand`, and not a library
 *
 * A rich-text editor is the one component here that cannot be assembled out of
 * Tailwind utilities and a `v-model`. The two honest options were a dependency
 * — ProseMirror or TipTap, which is a document model, a schema and a plugin
 * system — and the browser's own editing surface. This is the second, because
 * the thing being edited is **not** this editor's document model: it is a
 * `.docx` or a text file, and what reaches the server is the small subset
 * `App\Support\EditorHtml` admits and `WordDocumentConverter` can write back.
 * A schema-driven editor would hold a far richer document than that subset,
 * which means offering formatting that is silently dropped on save — the one
 * failure this feature is built to avoid.
 *
 * `document.execCommand` is deprecated and is also the only API every browser
 * implements for this. Nothing here depends on its fancier commands: six
 * marks, two lists, four alignments and a heading, all of which it does
 * reliably. The output is cleaned on the server anyway, so a browser's
 * idiosyncratic markup — `<b>` in one, `<span style>` in another, a `<div>` per
 * line in a third — is normalised in one place rather than fought here.
 *
 * ## Two rules that are load-bearing
 *
 * **The surface is written to exactly once, and never from a watcher on every
 * keystroke.** Assigning `innerHTML` destroys the selection, so a two-way bind
 * that echoed its own output back would move the caret to the start of the
 * document on every character typed. The watcher therefore applies an incoming
 * value only when it differs from what the surface already holds, which is
 * true for an external change — restoring a draft, discarding one — and false
 * for the value this component just emitted.
 *
 * **Nothing is pasted as markup.** A paste from Word or a web page carries
 * fonts, colours, classes and sometimes script; `paste` is intercepted and the
 * clipboard's *plain text* is inserted instead. Formatting is reapplied with
 * the toolbar, which is a small cost once against markup nobody can see
 * arriving in a document that other people will open. It is also the same
 * decision `OfficeRenderer` made about a spreadsheet's cells.
 */
/**
 * The colours offered, and why there are eight of them and a picker.
 *
 * A grid of swatches is faster than a colour wheel for the thing people
 * actually do — mark a heading, flag a correction in red — and these are the
 * brand's own two accents beside the six an office document uses. The native
 * picker is there as well, because refusing somebody the exact blue their
 * division's letterhead uses would be a restriction with no reason behind it:
 * any colour resolves to six hex digits, which is all OOXML stores.
 */
const SWATCHES = [
    ['#0f172a', 'Near black'],
    ['#475569', 'Grey'],
    ['#07559e', 'DOST blue'],
    ['#00aeef', 'Brand cyan'],
    ['#047857', 'Green'],
    ['#b45309', 'Amber'],
    ['#be123c', 'Red'],
    ['#6d28d9', 'Violet'],
];

export default defineComponent({
    name: 'RichTextEditor',
    emits: ['update:modelValue', 'update:orientation', 'update:paper'],
    props: {
        modelValue: { type: String, default: '' },
        /**
         * The file being edited, so a picture can be stored against it.
         *
         * Null leaves the picture button off. The editor is the only caller
         * and always has one, but a surface that mints uploads against
         * `undefined` is a surface that 404s at the worst moment.
         */
        publicId: { type: String, default: null },
        /**
         * Which way up the paper is.
         *
         * A property of the document's section rather than of anything in its
         * body, so it is a prop and an event rather than something the markup
         * carries — there is no element in this subset that could mean "the
         * rest of this is landscape".
         */
        orientation: { type: String, default: 'portrait' },
        orientations: { type: Array, default: () => ['portrait', 'landscape'] },
        /**
         * Which sheet, and the sheets on offer with their pixel sizes.
         *
         * The sizes come down from the server rather than being written out
         * here, because `WordDocumentConverter::PAPERS` is what the writer
         * puts in the file: a page drawn from a second copy of those numbers
         * is a canvas that disagrees with the document it saves.
         */
        paper: { type: String, default: 'letter' },
        papers: {
            type: Array,
            default: () => ([{ value: 'letter', label: 'Letter', width: 816, height: 1056 }]),
        },
        /**
         * The typefaces and sizes this subset carries, from `EditorHtml`.
         *
         * Sent rather than written out here, because that class is the
         * statement of what survives a save: a family offered by a hard-coded
         * list in this file is a family somebody picks and the sanitiser then
         * drops, which is formatting lost between two autosaves.
         */
        families: { type: Array, default: () => [] },
        sizes: { type: Array, default: () => [] },
    },
    setup(props, { emit }) {
        const surface = ref(null);

        /*
         * Which marks are on at the caret, so the toolbar shows state rather
         * than only sending commands. Read from `queryCommandState`, which is
         * the same deprecated-and-universal API as the commands themselves.
         */
        const active = ref({});

        const refreshActive = () => {
            const state = {};

            for (const command of ['bold', 'italic', 'underline', 'strikeThrough',
                'insertUnorderedList', 'insertOrderedList', 'superscript', 'subscript']) {
                try {
                    state[command] = document.queryCommandState(command);
                } catch {
                    state[command] = false;
                }
            }

            try {
                state.block = (document.queryCommandValue('formatBlock') || '').toLowerCase();
            } catch {
                state.block = '';
            }

            /*
             * The typeface and the size at the caret, read from the *computed*
             * style of the node the selection is in rather than from
             * `queryCommandValue`.
             *
             * For the family that API answers with whatever spelling the
             * browser stored, quotes and all, and for the size it answers on
             * the seven-step `<font>` scale, which has no points in it — so
             * neither can be compared with a dropdown's value. The computed
             * style is the one answer that is always in real units, and it is
             * also the honest one: it is what the writer is looking at.
             */
            const node = window.getSelection?.()?.anchorNode ?? null;
            const element = node instanceof HTMLElement ? node : node?.parentElement ?? null;

            state.family = '';
            state.size = '';

            if (element && surface.value?.contains(element)) {
                const computed = window.getComputedStyle(element);
                const face = (computed.fontFamily || '').split(',')[0].replace(/["']/g, '').trim();

                state.family = props.families.find((name) => name.toLowerCase() === face.toLowerCase()) ?? '';
                state.size = String(Math.round(parseFloat(computed.fontSize || '0') * 0.75) || '');
            }

            active.value = state;
        };

        const emitValue = () => {
            emit('update:modelValue', surface.value?.innerHTML ?? '');
            refreshActive();
            layoutPages();
        };

        /**
         * Where each page ends, so what is typed after a break is on page 2.
         *
         * A page break has to *finish the page it is on*: the rest of that
         * sheet stays blank, the next sheet starts, and the first line after
         * the break sits an inch down from its top edge. Drawn as a band of a
         * fixed height, it only pushed the text a little way down one long
         * sheet, which is a gap in a page and not a new page.
         *
         * So each break is measured and given the height that actually
         * reaches the next page: what is left of the page it falls on, the
         * gutter between the two sheets, and the top margin of the new one.
         * This is **not** pagination — nothing here decides where a page
         * would end on its own, which is the thing the converter cannot
         * promise. It lays out a boundary the writer put there, whose
         * position is theirs and is in the file.
         *
         * The heights are written into a stylesheet of this component's own
         * rather than onto the elements, because an inline style on an `<hr>`
         * would be in the markup `emitValue()` reads — so every measurement
         * would mark the document dirty, and the autosave would be writing
         * drafts that differ from what the sanitiser keeps.
         *
         * A break beyond the bottom of its page — text that has overrun the
         * sheet, which it may, since there is no automatic pagination — gets
         * no fill at all and the gutter begins where it stands. That is the
         * honest answer: the sheet is a likeness, and a break cannot be drawn
         * further up the page than it is.
         */
        const sheet = computed(() => {
            const chosen = props.papers.find((one) => one.value === props.paper) ?? props.papers[0];
            const width = chosen?.width ?? 816;
            const height = chosen?.height ?? 1056;

            // The server sends every sheet portrait side up — one statement of
            // each size — and turning it is this editor's own job, exactly as
            // it is the writer's when it sets the section.
            return props.orientation === 'landscape'
                ? { width: height, height: width }
                : { width, height };
        });

        const MARGIN_PX = 96;

        /** `border-slate-800`, the colour a ruled cell is drawn in. */
        const RULE_COLOR = '#1e293b';
        const GUTTER_PX = 12;

        /*
         * The stylesheet is made here rather than rendered, because it is not
         * part of the page: Vue would own its contents, and these rules are
         * written and re-written synchronously between two measurements.
         */
        let pageRules = null;
        let laying = false;

        /** Where each sheet begins, in the surface's own coordinates. */
        const pages = ref([0]);

        const layoutPages = () => {
            if (laying) return;

            laying = true;

            requestAnimationFrame(() => {
                laying = false;

                const el = surface.value;

                if (! el || ! pageRules) return;

                const styles = pageRules;
                const blocks = Array.from(el.children);
                const rules = [];
                const sheets = [0];

                // Everything the last pass decided goes first, or a block it
                // pushed would still be carrying that push while this pass
                // measures where it falls.
                styles.textContent = '';

                /*
                 * **The unit is a block, except inside a table, where it is
                 * a row.** A table is one child of the surface, so a table
                 * taller than a page could never be moved anywhere that
                 * would help — it failed the "would it fit?" guard below and
                 * was left to overrun, which drew the gutter straight
                 * through the middle of whichever row happened to be there.
                 * A row cut in half is the one thing a page break must not
                 * do, and a word processor does not do it.
                 *
                 * So a tall table contributes its rows instead of itself.
                 * The push is written onto the row's cells rather than onto
                 * the row, because padding on a `tr` does nothing — which
                 * also means a ruled cell's own lines run down through the
                 * gutter, and that is the honest cost of keeping the row
                 * whole.
                 */
                const units = [];

                blocks.forEach((block, index) => {
                    const selector = '.doc-surface > :nth-child(' + (index + 1) + ')';
                    const rows = block.tagName === 'TABLE'
                        ? Array.from(block.querySelectorAll(':scope > thead > tr, :scope > tbody > tr, :scope > tr'))
                        : [];

                    if (rows.length < 2 || block.offsetHeight <= sheet.value.height - (2 * MARGIN_PX)) {
                        units.push({ el: block, selector, broken: block.tagName === 'HR', cells: false });

                        return;
                    }

                    rows.forEach((row, rowIndex) => {
                        units.push({
                            el: row,
                            selector: selector + ' tr:nth-child(' + (rowIndex + 1) + ') > *',
                            broken: false,
                            cells: true,
                            ruled: block.hasAttribute('border'),
                        });
                    });
                });

                /*
                 * Measured with rectangles rather than with `offsetTop`,
                 * which is not a correction of style but of a wrong answer.
                 * A `tr`'s `offsetParent` is its **table**, not the nearest
                 * positioned ancestor, so every row reported its position
                 * from the top of the table — out by however far down the
                 * page the table began, which put every push a page-edge or
                 * two away from where it belonged and left rows cut after
                 * all. A rectangle against the surface's own is the same
                 * number for a block and for a row.
                 */
                const measure = () => {
                    const base = el.getBoundingClientRect().top;

                    return units.map((unit) => {
                        const box = unit.el.getBoundingClientRect();

                        return { top: box.top - base, height: box.height };
                    });
                };

                let metrics = measure();

                let pageTop = 0;

                for (let index = 0; index < units.length; index++) {
                    const { top, height } = metrics[index];
                    const textBottom = pageTop + sheet.value.height - MARGIN_PX;
                    const nextTextTop = pageTop + sheet.value.height + GUTTER_PX + MARGIN_PX;
                    const broken = units[index].broken;

                    /*
                     * A block that would run off the bottom of the page goes
                     * to the next one whole, which is what a word processor
                     * does and what the gap has to be for the drawing to mean
                     * anything. Two guards keep it from looping: a block
                     * already at the top of its page has nowhere further to
                     * go, and one taller than a page would never fit on any
                     * of them, so both are left to overrun.
                     */
                    const overruns = top + height > textBottom
                        && top > pageTop + MARGIN_PX + 1
                        && height <= sheet.value.height - (2 * MARGIN_PX);

                    if (! broken && ! overruns) {
                        continue;
                    }

                    const gap = nextTextTop - top;

                    /*
                     * A pushed row keeps the gap inside its own cells —
                     * padding on a `tr` does nothing — so its box starts
                     * back on the page above, and the cell's own left and
                     * right rules were therefore drawn down the whole of
                     * that blank and across the gutter. The row was whole
                     * and the table looked torn.
                     *
                     * So for a pushed row the real side rules are taken out
                     * (`hidden`, which in a collapsed table takes the
                     * neighbour's matching edge with it, which is the same
                     * line) and the three rules that should be there are
                     * painted inside the box instead, offset by exactly the
                     * gap. They sit on the padding box's own edges rather
                     * than the content box's, because the content box is
                     * inset by the cell's horizontal padding and a rule
                     * drawn there would float inside the cell.
                     *
                     * The row above keeps its bottom rule, so the table
                     * closes on the first page and opens again on the
                     * second, which is what a split table looks like.
                     * Unruled tables get the hiding and no painting: their
                     * cell lines are the surface's own guide, and a guide
                     * missing from one row costs nothing.
                     */
                    rules.push(
                        units[index].selector
                        + (broken
                            ? '{height:' + gap + 'px}'
                            : '{padding-top:' + gap + 'px'
                                + (units[index].cells ? ';border-left-style:hidden;border-right-style:hidden' : '')
                                + '}'),
                    );

                    /*
                     * **One line per edge, not one per cell.** A collapsed
                     * table draws a single rule between two cells; painting
                     * each cell its own left *and* right put two of them
                     * side by side, so the pushed row came out visibly
                     * heavier than every row under it. Each cell paints its
                     * left and its top, and only the last paints a right —
                     * which is the same count of lines the collapse gives.
                     */
                    if (units[index].cells && units[index].ruled) {
                        const run = 'calc(100% - ' + gap + 'px)';
                        const rule = 'linear-gradient(' + RULE_COLOR + ',' + RULE_COLOR + ')';
                        const paint = (sides) => ';background-image:' + sides.map(() => rule).join(',')
                            + ';background-size:' + sides.map((side) => side === 'top' ? '100% 1px' : '1px ' + run).join(',')
                            + ';background-position:' + sides.map((side) => (side === 'right' ? 'right ' : 'left ') + gap + 'px').join(',')
                            + ';background-repeat:no-repeat'
                            + ';background-origin:padding-box;background-clip:padding-box';

                        rules.push(units[index].selector + '{' + paint(['left', 'top']).slice(1) + '}');
                        rules.push(
                            units[index].selector + ':last-child{' + paint(['left', 'top', 'right']).slice(1) + '}',
                        );
                    }

                    pageTop = pageTop + sheet.value.height + GUTTER_PX;
                    sheets.push(pageTop);

                    /*
                     * Applied now, and everything below re-measured in one
                     * read: the next block's position depends on this gap,
                     * and reading them one at a time would force a layout per
                     * paragraph instead of one per page.
                     */
                    styles.textContent = rules.join('');
                    metrics = measure();
                }

                /*
                 * The last sheet is a whole page too. Without this the paper
                 * stops under the final line, so page 2 of a three-line
                 * document reads as a strip rather than as a page.
                 */
                rules.push('.doc-surface{min-height:' + (pageTop + sheet.value.height) + 'px}');
                pages.value = sheets;

                styles.textContent = rules.join('');
            });
        };

        const apply = (command, value = null) => {
            // Focus first: a command runs against the selection, and a click
            // on a toolbar button has already taken focus out of the surface
            // in some browsers.
            surface.value?.focus();
            document.execCommand(command, false, value);
            emitValue();
        };

        /*
         * A heading is a block format, and "none of them" is a paragraph. The
         * select sends `<p>` rather than an empty value, because clearing a
         * block format with `formatBlock` is not a thing `execCommand` can be
         * asked to do.
         */
        const setBlock = (event) => apply('formatBlock', event.target.value || 'p');

        /*
         * The three typography commands, and why each is driven differently.
         *
         * `styleWithCSS` is on, so `foreColor` and `fontName` write a `style`
         * — which is the vocabulary `EditorHtml` admits — rather than a
         * `<font>` tag. That leaves one hole: **`fontSize` only speaks the
         * seven-step HTML scale**, with no points anywhere in it, and there is
         * no `execCommand` that sets a real size.
         *
         * So the size is set by the one arrangement that works in every
         * browser: ask for the sentinel step with CSS *off*, which writes
         * `<font size="7">` around exactly the runs the selection covers —
         * including the awkward ones a hand-rolled range walk gets wrong, a
         * selection crossing three paragraphs or starting mid-word — and then
         * rewrite those tags into spans carrying the size that was actually
         * chosen. The browser does the selection arithmetic; we do the units.
         */
        const SIZE_SENTINEL = '7';

        const setFamily = (event) => {
            const family = event.target.value;

            if (family === '') return;

            apply('fontName', family);
        };

        const setSize = (event) => {
            const points = parseInt(event.target.value, 10);

            if (! Number.isFinite(points)) return;

            surface.value?.focus();

            try {
                document.execCommand('styleWithCSS', false, false);
                document.execCommand('fontSize', false, SIZE_SENTINEL);
            } finally {
                document.execCommand('styleWithCSS', false, true);
            }

            for (const tag of surface.value?.querySelectorAll(`font[size="${SIZE_SENTINEL}"]`) ?? []) {
                const span = document.createElement('span');
                span.style.fontSize = `${points}pt`;

                while (tag.firstChild) span.appendChild(tag.firstChild);

                tag.replaceWith(span);
            }

            emitValue();
        };

        const setColour = (value) => {
            if (! value) return;

            apply('foreColor', value);
        };

        /**
         * A page break: where this page ends and the next one begins.
         *
         * It is a *decision*, not formatting, and it is the one thing in the
         * ribbon that outlives the editor's own drawing — `<hr>` here becomes
         * `addPageBreak()` in the document, which is the same construct Word
         * writes for Ctrl+Enter, and comes back as this on the next open.
         *
         * An empty paragraph goes in after it so the caret has somewhere to
         * land: a break at the very end of a document with nothing following
         * is one nobody can type past.
         */
        const pageBreak = () => {
            surface.value?.focus();
            document.execCommand('insertHTML', false, '<hr><p><br></p>');
            emitValue();
        };

        /*
         * Ctrl+Enter, because that is the shortcut for this in every word
         * processor there is and the first thing somebody tries.
         */
        const onKeyDown = (event) => {
            if ((event.ctrlKey || event.metaKey) && event.key === 'Enter') {
                event.preventDefault();
                pageBreak();
            }
        };

        const link = () => {
            const href = window.prompt('Link to which address?', 'https://');

            if (! href) return;

            apply('createLink', href);
        };

        /*
         * A picture.
         *
         * Uploaded **first** and inserted by URL, never pasted in as a `data:`
         * URI. The column holds a link and never a payload — see
         * `EditorHtml::IMAGE_SRC` — and the upload is where `UploadPolicy`
         * gets its say, which is the gate every other byte in this
         * application passes. Inserting first and uploading later is the
         * tempting order and it loses the picture the moment the autosave
         * fires in between: the sanitiser would drop a `data:` src on its way
         * into the draft.
         */
        const picking = ref(null);
        const uploading = ref(false);

        const chooseImage = () => {
            if (! props.publicId || uploading.value) return;

            picking.value?.click();
        };

        const placeImage = async (event) => {
            const chosen = event.target.files?.[0] ?? null;

            // Cleared immediately, so choosing the same picture twice in a row
            // still raises `change` the second time.
            event.target.value = '';

            if (! chosen) return;

            uploading.value = true;

            try {
                const body = new FormData();
                body.append('public_id', props.publicId);
                body.append('image', chosen);

                const response = await fetch('/files/editor/image', {
                    method: 'POST',
                    headers: { Accept: 'application/json', ...csrfHeaders() },
                    credentials: 'same-origin',
                    body,
                });

                const payload = await response.json().catch(() => ({}));

                if (! response.ok) {
                    /*
                     * The server's own sentence, which says *why* — the
                     * format, the size, the policy. A generic "upload failed"
                     * here would discard the one thing the person needs in
                     * order to try something that works.
                     */
                    throw new Error(payload?.errors?.image?.[0] ?? payload?.message ?? 'That picture could not be added.');
                }

                surface.value?.focus();
                document.execCommand('insertHTML', false, `<img src="${payload.url}">`);
                emitValue();
            } catch (error) {
                pushToast({
                    title: 'The picture was not added',
                    message: error.message,
                    tone: 'error',
                });
            } finally {
                uploading.value = false;
            }
        };

        /*
         * A selected picture, and why the controls are an overlay rather than
         * a row in the ribbon.
         *
         * Word's picture options are *about one picture*, and a reader with
         * two pictures in a document has to be able to see which one a width
         * or a wrap applies to. A ribbon group cannot say that; a panel
         * attached to the picture says it without a word. It also keeps the
         * ribbon honest — every button there acts on the caret, and a picture
         * is not a caret position.
         *
         * Nothing is written into the markup to mark a selection: no class,
         * no attribute. The ring is drawn by the overlay, so what the surface
         * holds is what gets saved, and the sanitiser does not have to be
         * trusted to strip an editing artefact.
         */
        const canvas = ref(null);
        const picked = ref(null);
        const box = ref({ top: 0, left: 0, width: 0, height: 0 });
        const wrap = ref('inline');

        /*
         * Where the picture is, in the canvas's own scrolling coordinates.
         *
         * Measured rather than read off the attributes, because the attribute
         * is a request and `max-width: 100%` is the answer: a picture wider
         * than the page is drawn narrower than it claims, and a handle placed
         * at its claimed corner would be out in the margin.
         */
        const measure = () => {
            if (! picked.value || ! canvas.value) return;

            const image = picked.value.getBoundingClientRect();
            const frame = canvas.value.getBoundingClientRect();

            box.value = {
                top: image.top - frame.top + canvas.value.scrollTop,
                left: image.left - frame.left + canvas.value.scrollLeft,
                width: image.width,
                height: image.height,
            };
        };

        const pick = (image) => {
            picked.value = image;
            wrap.value = image?.getAttribute('data-wrap') || 'inline';
            measure();
        };

        const release = () => {
            picked.value = null;
        };

        /** A click lands on a picture or it does not; there is no third case. */
        const onSurfaceClick = (event) => {
            const target = event.target;

            if (target instanceof HTMLImageElement && surface.value?.contains(target)) {
                pick(target);

                return;
            }

            release();
        };

        const setWrap = (value) => {
            if (! picked.value) return;

            // `inline` is the absence of the attribute, not a value of it:
            // `EditorHtml::wrapOf()` answers null for it, and a document whose
            // every picture carries `data-wrap="inline"` would be stating the
            // default in every tag.
            if (value === 'inline') {
                picked.value.removeAttribute('data-wrap');
            } else {
                picked.value.setAttribute('data-wrap', value);
            }

            wrap.value = value;
            emitValue();
            // After the paint: a float changes where the picture is.
            requestAnimationFrame(measure);
        };

        /** Both dimensions, always, because the converter sizes from the pair. */
        const sizeTo = (width) => {
            const image = picked.value;

            if (! image) return;

            const ratio = (image.naturalHeight || image.height || 1) / (image.naturalWidth || image.width || 1);
            const bounded = Math.max(16, Math.min(4000, Math.round(width)));

            image.setAttribute('width', String(bounded));
            image.setAttribute('height', String(Math.max(16, Math.round(bounded * ratio))));
            measure();
        };

        /** A step, for a keyboard and for the two buttons beside the handle. */
        const scale = (factor) => {
            if (! picked.value) return;

            sizeTo((picked.value.getBoundingClientRect().width || 1) * factor);
            emitValue();
        };

        const fitToPage = () => {
            if (! picked.value || ! surface.value) return;

            const room = surface.value.clientWidth
                - parseFloat(getComputedStyle(surface.value).paddingLeft || '0')
                - parseFloat(getComputedStyle(surface.value).paddingRight || '0');

            sizeTo(room);
            emitValue();
        };

        /*
         * The corner handle.
         *
         * Pointer events rather than mouse events, so a trackpad, a pen and a
         * touch screen all drag it, and `setPointerCapture` so the drag keeps
         * following the pointer when it leaves the 12px square — which it does
         * immediately, every time.
         */
        const dragging = ref(false);

        const startDrag = (event) => {
            if (! picked.value) return;

            event.preventDefault();
            dragging.value = true;

            const from = event.clientX;
            const width = picked.value.getBoundingClientRect().width;
            const handle = event.currentTarget;

            handle.setPointerCapture?.(event.pointerId);

            const move = (moved) => sizeTo(width + (moved.clientX - from));

            const stop = () => {
                handle.removeEventListener('pointermove', move);
                handle.removeEventListener('pointerup', stop);
                handle.removeEventListener('pointercancel', stop);
                dragging.value = false;
                emitValue();
            };

            handle.addEventListener('pointermove', move);
            handle.addEventListener('pointerup', stop);
            handle.addEventListener('pointercancel', stop);
        };

        const removePicture = () => {
            if (! picked.value) return;

            picked.value.remove();
            release();
            emitValue();
        };

        const onPaste = (event) => {
            event.preventDefault();

            const text = event.clipboardData?.getData('text/plain') ?? '';

            if (text !== '') document.execCommand('insertText', false, text);

            emitValue();
        };

        /*
         * The overlay is positioned, so anything that moves the picture has to
         * move it too: the canvas scrolling, the window resizing, and the
         * surface reflowing as somebody types above the picture.
         */
        const follow = () => {
            if (picked.value) measure();
        };

        onMounted(() => {
            pageRules = document.createElement('style');
            document.head.appendChild(pageRules);

            if (surface.value) surface.value.innerHTML = props.modelValue ?? '';

            layoutPages();
            window.addEventListener('resize', follow);
            canvas.value?.addEventListener('scroll', follow, { passive: true });

            /*
             * Paragraphs rather than `<div>`s for Enter, where the browser
             * allows it to be asked. It is only a hint — `EditorHtml` renames
             * a `<div>` holding inline content to a `<p>` for the browsers
             * that ignore this — but asking means the markup is right at the
             * source for most people.
             */
            try {
                document.execCommand('defaultParagraphSeparator', false, 'p');
            } catch {
                // Not supported here; the server normalises it.
            }

            /*
             * Marks are written as CSS rather than as `<font>` tags, which is
             * what lets the colour and the typeface arrive in the one
             * vocabulary `EditorHtml` reads. The size command turns this off
             * for exactly one call and puts it back.
             */
            try {
                document.execCommand('styleWithCSS', false, true);
            } catch {
                // Older engines write tags instead; `EditorHtml` renames them.
            }
        });

        onBeforeUnmount(() => {
            pageRules?.remove();
            pageRules = null;
            window.removeEventListener('resize', follow);
            canvas.value?.removeEventListener('scroll', follow);
        });

        // Turning the paper, or changing it, moves where every page ends.
        watch(sheet, () => layoutPages());

        watch(() => props.modelValue, (value) => {
            if (! surface.value) return;

            // An external change only — see the note above about the caret.
            if ((value ?? '') !== surface.value.innerHTML) {
                surface.value.innerHTML = value ?? '';
                // The selected picture was a node in the markup that has just
                // been thrown away, so the overlay is pointing at nothing.
                release();
                layoutPages();
            }
        });

        return {
            surface, canvas, active, apply, setBlock, link, onPaste, emitValue, refreshActive,
            pageBreak, onKeyDown, pages, sheet,
            chooseImage, picking, placeImage, uploading,
            setFamily, setSize, setColour, swatches: SWATCHES,
            picked, box, wrap, onSurfaceClick, setWrap, scale, fitToPage, startDrag,
            dragging, removePicture, release, follow,
        };
    },
    template: `
    <!--
        A document editor that looks like one.

        The three parts are the ones every word processor has and they are
        here for the same reasons. A **ribbon** that does not move, because a
        toolbar that scrolls away is a toolbar somebody scrolls back to. A
        **canvas** — the grey field — which is what makes the page read as an
        object sitting on something rather than as a panel with wide padding.
        And the **page** itself: 816px is 8.5in at 96dpi and the margin is a
        real inch, so a line wraps roughly where it will wrap on paper.

        It **paginates**: a block that would run off the bottom of a page
        moves to the next one whole, the sheet below it is drawn, and the
        writing carries on an inch from its top edge — which is the behaviour
        somebody expects of a page and the reason the page is drawn at all.
        Ctrl+Enter forces one, as in Word, and that break is real in the file.

        It is still a *likeness* and not a print preview, and the honest part
        is where it breaks: this lays out our own measurement of our own
        drawing, where Word lays the document out with its own metrics when it
        opens the file. So the pages agree closely and not exactly, and the
        thing that is certain is the break somebody put there on purpose.
    -->
    <div class="flex min-h-0 flex-1 flex-col overflow-hidden bg-white">
        <div class="flex flex-wrap items-center gap-1 border-b border-slate-200 bg-slate-100 px-3 py-2">
            <select
                class="ribbon-select mr-1 h-9 w-[7.5rem] rounded-lg border border-slate-300 bg-white pl-2.5 text-sm font-semibold text-slate-700"
                :value="['h1','h2','h3','h4'].includes(active.block) ? active.block : 'p'"
                aria-label="Paragraph style"
                @change="setBlock">
                <option value="p">Body text</option>
                <option value="h1">Heading 1</option>
                <option value="h2">Heading 2</option>
                <option value="h3">Heading 3</option>
                <option value="h4">Heading 4</option>
            </select>

            <!--
                Typeface and size, next to the paragraph style, because all
                three answer "what does this text look like" and a writer
                reaches for them together.

                Each is a select over the server's own list rather than a free
                text box: a face Word cannot find is substituted silently on
                whatever machine opens the document, so a typo here is a
                document that looks different to everyone who reads it — see
                EditorHtml::FONT_FAMILIES. The blank option is what the caret
                shows when the text is in the document's own face, which is
                most of it, and is not something to choose.
            -->
            <select
                class="ribbon-select h-9 w-[10.5rem] rounded-lg border border-slate-300 bg-white pl-2.5 text-sm text-slate-700"
                :value="active.family"
                aria-label="Typeface"
                @change="setFamily">
                <option value="">Default font</option>
                <option v-for="family in families" :key="family" :value="family">{{ family }}</option>
            </select>

            <select
                class="ribbon-select ml-1 h-9 w-[4.5rem] rounded-lg border border-slate-300 bg-white pl-2.5 text-sm text-slate-700"
                :value="sizes.map(String).includes(active.size) ? active.size : ''"
                aria-label="Font size"
                @change="setSize">
                <option value="">Size</option>
                <option v-for="size in sizes" :key="size" :value="size">{{ size }}</option>
            </select>

            <span class="mx-1.5 h-6 w-px bg-slate-300"></span>

            <button type="button" title="Bold" aria-label="Bold"
                class="h-9 w-9 rounded-lg text-sm text-slate-600 transition hover:bg-white hover:text-[#07559e]"
                :class="active.bold ? 'bg-white text-[#07559e] shadow-sm' : ''"
                @click="apply('bold')"><i class="fa-solid fa-bold"></i></button>
            <button type="button" title="Italic" aria-label="Italic"
                class="h-9 w-9 rounded-lg text-sm text-slate-600 transition hover:bg-white hover:text-[#07559e]"
                :class="active.italic ? 'bg-white text-[#07559e] shadow-sm' : ''"
                @click="apply('italic')"><i class="fa-solid fa-italic"></i></button>
            <button type="button" title="Underline" aria-label="Underline"
                class="h-9 w-9 rounded-lg text-sm text-slate-600 transition hover:bg-white hover:text-[#07559e]"
                :class="active.underline ? 'bg-white text-[#07559e] shadow-sm' : ''"
                @click="apply('underline')"><i class="fa-solid fa-underline"></i></button>
            <button type="button" title="Strike-through" aria-label="Strike-through"
                class="h-9 w-9 rounded-lg text-sm text-slate-600 transition hover:bg-white hover:text-[#07559e]"
                :class="active.strikeThrough ? 'bg-white text-[#07559e] shadow-sm' : ''"
                @click="apply('strikeThrough')"><i class="fa-solid fa-strikethrough"></i></button>

            <!-- Superscript and subscript are one w:vertAlign in the
                 document, so the two buttons are mutually exclusive there and
                 the browser's own commands already behave that way. -->
            <button type="button" title="Superscript" aria-label="Superscript"
                class="h-9 w-9 rounded-lg text-sm text-slate-600 transition hover:bg-white hover:text-[#07559e]"
                :class="active.superscript ? 'bg-white text-[#07559e] shadow-sm' : ''"
                @click="apply('superscript')"><i class="fa-solid fa-superscript"></i></button>
            <button type="button" title="Subscript" aria-label="Subscript"
                class="h-9 w-9 rounded-lg text-sm text-slate-600 transition hover:bg-white hover:text-[#07559e]"
                :class="active.subscript ? 'bg-white text-[#07559e] shadow-sm' : ''"
                @click="apply('subscript')"><i class="fa-solid fa-subscript"></i></button>

            <span class="mx-1.5 h-6 w-px bg-slate-300"></span>

            <!--
                Colour, as a row of swatches and a picker.

                A details/summary rather than a component with open state: the
                browser closes it on a click outside and on Escape, keeps it
                keyboard-reachable, and needs no watcher — three behaviours a
                hand-rolled dropdown has to be given and usually is not.
            -->
            <details class="relative">
                <summary class="flex h-9 w-9 cursor-pointer list-none items-center justify-center rounded-lg text-sm text-slate-600 transition hover:bg-white hover:text-[#07559e]" title="Text colour" aria-label="Text colour">
                    <i class="fa-solid fa-palette"></i>
                </summary>
                <div class="absolute left-0 top-full z-20 mt-1 w-[11.5rem] rounded-xl border border-slate-200 bg-white p-2 shadow-lg">
                    <div class="grid grid-cols-4 gap-1.5">
                        <button
                            v-for="swatch in swatches"
                            :key="swatch[0]"
                            type="button"
                            class="h-7 w-7 rounded-lg border border-slate-300 transition hover:scale-110"
                            :style="{ backgroundColor: swatch[0] }"
                            :title="swatch[1]"
                            :aria-label="swatch[1]"
                            @click="setColour(swatch[0])"></button>
                    </div>
                    <label class="mt-2 flex items-center gap-2 text-xs font-semibold text-slate-600">
                        <input type="color" class="h-7 w-10 cursor-pointer rounded border border-slate-300 bg-white p-0.5" @change="setColour($event.target.value)" />
                        Any colour
                    </label>
                </div>
            </details>

            <span class="mx-1.5 h-6 w-px bg-slate-300"></span>

            <button type="button" title="Bulleted list" aria-label="Bulleted list"
                class="h-9 w-9 rounded-lg text-sm text-slate-600 transition hover:bg-white hover:text-[#07559e]"
                :class="active.insertUnorderedList ? 'bg-white text-[#07559e] shadow-sm' : ''"
                @click="apply('insertUnorderedList')"><i class="fa-solid fa-list-ul"></i></button>
            <button type="button" title="Numbered list" aria-label="Numbered list"
                class="h-9 w-9 rounded-lg text-sm text-slate-600 transition hover:bg-white hover:text-[#07559e]"
                :class="active.insertOrderedList ? 'bg-white text-[#07559e] shadow-sm' : ''"
                @click="apply('insertOrderedList')"><i class="fa-solid fa-list-ol"></i></button>

            <span class="mx-1.5 h-6 w-px bg-slate-300"></span>

            <button type="button" title="Align left" aria-label="Align left"
                class="h-9 w-9 rounded-lg text-sm text-slate-600 transition hover:bg-white hover:text-[#07559e]"
                @click="apply('justifyLeft')"><i class="fa-solid fa-align-left"></i></button>
            <button type="button" title="Align centre" aria-label="Align centre"
                class="h-9 w-9 rounded-lg text-sm text-slate-600 transition hover:bg-white hover:text-[#07559e]"
                @click="apply('justifyCenter')"><i class="fa-solid fa-align-center"></i></button>
            <button type="button" title="Align right" aria-label="Align right"
                class="h-9 w-9 rounded-lg text-sm text-slate-600 transition hover:bg-white hover:text-[#07559e]"
                @click="apply('justifyRight')"><i class="fa-solid fa-align-right"></i></button>
            <button type="button" title="Justify" aria-label="Justify"
                class="h-9 w-9 rounded-lg text-sm text-slate-600 transition hover:bg-white hover:text-[#07559e]"
                @click="apply('justifyFull')"><i class="fa-solid fa-align-justify"></i></button>

            <span class="mx-1.5 h-6 w-px bg-slate-300"></span>

            <button type="button" title="Insert link" aria-label="Insert link"
                class="h-9 w-9 rounded-lg text-sm text-slate-600 transition hover:bg-white hover:text-[#07559e]"
                @click="link()"><i class="fa-solid fa-link"></i></button>
            <!-- The file input is never seen. A styled label over a hidden
                 input is the usual trick and it cannot sit in a row of
                 buttons without fighting their sizing, so the button drives
                 the input instead. -->
            <input ref="picking" type="file" class="hidden" accept="image/png,image/jpeg,image/gif" @change="placeImage" />
            <button v-if="publicId" type="button" title="Insert a picture" aria-label="Insert a picture"
                class="h-9 w-9 rounded-lg text-sm text-slate-600 transition hover:bg-white hover:text-[#07559e] disabled:opacity-50"
                :disabled="uploading"
                @click="chooseImage"><i :class="uploading ? 'fa-solid fa-spinner fa-spin' : 'fa-solid fa-image'"></i></button>
            <select
                class="ribbon-select mr-1 h-9 w-[6.5rem] rounded-lg border border-slate-300 bg-white pl-2.5 text-sm font-semibold text-slate-700"
                :value="paper"
                aria-label="Paper size"
                @change="$emit('update:paper', $event.target.value)">
                <option v-for="one in papers" :key="one.value" :value="one.value">
                    {{ one.label }}
                </option>
            </select>
            <select
                class="ribbon-select mr-1 h-9 w-[7.5rem] rounded-lg border border-slate-300 bg-white pl-2.5 text-sm font-semibold text-slate-700"
                :value="orientation"
                aria-label="Page orientation"
                @change="$emit('update:orientation', $event.target.value)">
                <option v-for="way in orientations" :key="way" :value="way">
                    {{ way === 'landscape' ? 'Landscape' : 'Portrait' }}
                </option>
            </select>

            <button type="button" title="Page break (Ctrl+Enter)" aria-label="Insert a page break"
                class="h-9 w-9 rounded-lg text-sm text-slate-600 transition hover:bg-white hover:text-[#07559e]"
                @click="pageBreak"><i class="fa-solid fa-file-circle-plus"></i></button>
            <button type="button" title="Clear formatting" aria-label="Clear formatting"
                class="h-9 w-9 rounded-lg text-sm text-slate-600 transition hover:bg-white hover:text-[#07559e]"
                @click="apply('removeFormat')"><i class="fa-solid fa-eraser"></i></button>
        </div>

        <!--
            The canvas scrolls, and the ribbon above it does not, which is why
            the scroll lives here rather than on the window. It takes whatever
            room the page has left, against the editor's own column,
            — rather than a viewport calculation that has to be corrected every
            time a notice is added above it.

            It is also the positioning context for the picture overlay, which
            therefore scrolls with the document instead of being recomputed on
            every frame.
        -->
        <div ref="canvas" class="doc-canvas relative min-h-0 flex-1 overflow-y-auto bg-slate-200 px-4 py-8">
            <!--
                One sheet per page, drawn *behind* the writing.

                The text is one continuous editable surface — it has to be,
                or the caret could not cross a page — so the pages cannot be
                boxes the text lives in. They are white cards laid under it at
                the offsets the layout pass worked out, which is what makes
                the gap between two pages the canvas itself rather than a band
                painted across one long sheet.
            -->
            <div class="relative mx-auto w-full" :style="{ maxWidth: sheet.width + 'px' }">
                <div
                    v-for="(top, index) in pages"
                    :key="index"
                    class="doc-sheet pointer-events-none absolute inset-x-0 bg-white"
                    :style="{ top: top + 'px', height: sheet.height + 'px' }"
                    aria-hidden="true"></div>

                <!--
                    And one band per gutter, drawn *over* the writing.

                    A page boundary is the one place a box may legitimately
                    span two sheets: a table row pushed to the next page
                    keeps the gap inside its own cells, so the table's side
                    rules run down through the canvas between them. The sheet
                    beneath cannot hide that, because it is beneath. This is
                    the canvas's own colour laid on top, so the gap reads as
                    a gap rather than as a document drawn across one.
                -->
                <div
                    v-for="(top, index) in pages.slice(1)"
                    :key="'gutter-' + index"
                    class="pointer-events-none absolute inset-x-0 z-10 bg-slate-200"
                    :style="{ top: (top - 12) + 'px', height: '12px' }"
                    aria-hidden="true"></div>

                <div
                    ref="surface"
                    class="doc-surface relative min-h-[1056px] px-[6rem] py-[6rem] text-slate-900 focus:outline-none"
                    contenteditable="true"
                    spellcheck="true"
                    @keydown="onKeyDown"
                    @input="emitValue"
                    @keyup="refreshActive"
                    @mouseup="refreshActive"
                    @click="onSurfaceClick"
                    @paste="onPaste"></div>
            </div>

            <!--
                The picture's own controls: Word's Picture Format tab, reduced
                to the four things that survive the round trip.

                The ring is pointer-events-none so a click goes through it to
                the picture underneath — otherwise selecting a picture would
                make it unselectable. The panel and the handle are the only
                parts that take the pointer.
            -->
            <template v-if="picked">
                <div
                    class="pointer-events-none absolute rounded ring-2 ring-[#00aeef]"
                    :style="{ top: box.top + 'px', left: box.left + 'px', width: box.width + 'px', height: box.height + 'px' }"
                    aria-hidden="true"></div>

                <div
                    class="absolute z-10 flex -translate-y-full items-center gap-0.5 rounded-xl border border-slate-200 bg-white px-1.5 py-1 shadow-lg"
                    :style="{ top: (box.top - 10) + 'px', left: box.left + 'px' }"
                    role="toolbar"
                    aria-label="Picture">
                    <button type="button" title="In line with text" aria-label="In line with text"
                        class="h-8 w-8 rounded-lg text-xs text-slate-600 transition hover:bg-slate-100 hover:text-[#07559e]"
                        :class="wrap === 'inline' ? 'bg-sky-100 text-[#07559e]' : ''"
                        @click="setWrap('inline')"><i class="fa-solid fa-align-justify"></i></button>
                    <button type="button" title="Wrap text around it" aria-label="Wrap text around it"
                        class="h-8 w-8 rounded-lg text-xs text-slate-600 transition hover:bg-slate-100 hover:text-[#07559e]"
                        :class="wrap === 'square' ? 'bg-sky-100 text-[#07559e]' : ''"
                        @click="setWrap('square')"><i class="fa-solid fa-image"></i></button>
                    <button type="button" title="Send behind text" aria-label="Send behind text"
                        class="h-8 w-8 rounded-lg text-xs text-slate-600 transition hover:bg-slate-100 hover:text-[#07559e]"
                        :class="wrap === 'behind' ? 'bg-sky-100 text-[#07559e]' : ''"
                        @click="setWrap('behind')"><i class="fa-solid fa-layer-group"></i></button>
                    <button type="button" title="Bring in front of text" aria-label="Bring in front of text"
                        class="h-8 w-8 rounded-lg text-xs text-slate-600 transition hover:bg-slate-100 hover:text-[#07559e]"
                        :class="wrap === 'front' ? 'bg-sky-100 text-[#07559e]' : ''"
                        @click="setWrap('front')"><i class="fa-solid fa-clone"></i></button>

                    <span class="mx-1 h-5 w-px bg-slate-200"></span>

                    <button type="button" title="Smaller" aria-label="Smaller"
                        class="h-8 w-8 rounded-lg text-xs text-slate-600 transition hover:bg-slate-100 hover:text-[#07559e]"
                        @click="scale(0.9)"><i class="fa-solid fa-minus"></i></button>
                    <!-- The measured width, which is what the reader sees. It
                         is not always the width attribute: a picture wider
                         than the page is drawn at the page's width. -->
                    <span class="min-w-[4.5rem] text-center text-xs font-semibold tabular-nums text-slate-600">{{ Math.round(box.width) }} px</span>
                    <button type="button" title="Larger" aria-label="Larger"
                        class="h-8 w-8 rounded-lg text-xs text-slate-600 transition hover:bg-slate-100 hover:text-[#07559e]"
                        @click="scale(1.1)"><i class="fa-solid fa-plus"></i></button>
                    <button type="button" title="Fit to the page width" aria-label="Fit to the page width"
                        class="h-8 w-8 rounded-lg text-xs text-slate-600 transition hover:bg-slate-100 hover:text-[#07559e]"
                        @click="fitToPage"><i class="fa-solid fa-arrows-left-right-to-line"></i></button>

                    <span class="mx-1 h-5 w-px bg-slate-200"></span>

                    <button type="button" title="Remove this picture" aria-label="Remove this picture"
                        class="h-8 w-8 rounded-lg text-xs text-slate-500 transition hover:bg-rose-50 hover:text-rose-600"
                        @click="removePicture"><i class="fa-solid fa-trash-can"></i></button>
                    <button type="button" title="Done" aria-label="Done"
                        class="h-8 w-8 rounded-lg text-xs text-slate-500 transition hover:bg-slate-100 hover:text-slate-700"
                        @click="release"><i class="fa-solid fa-xmark"></i></button>
                </div>

                <!-- One corner, not eight. The aspect ratio is kept whichever
                     way the drag goes, so a second axis would be a handle that
                     does the same thing as the first. -->
                <button
                    type="button"
                    class="absolute z-10 h-3.5 w-3.5 -translate-x-1/2 -translate-y-1/2 cursor-nwse-resize rounded-sm border-2 border-white bg-[#00aeef] shadow"
                    :style="{ top: (box.top + box.height) + 'px', left: (box.left + box.width) + 'px' }"
                    title="Drag to resize"
                    aria-label="Drag to resize"
                    @pointerdown="startDrag"></button>
            </template>
        </div>

        <!-- What the two layering options actually mean, in words. The dashed
             ring says "this picture is not in the flow"; only a sentence can
             say which side of the text it is on, and the editor cannot draw
             it — see app.css. -->
        <p v-if="picked && (wrap === 'behind' || wrap === 'front')" class="border-t border-slate-200 bg-slate-100 px-4 py-2 text-xs text-slate-600">
            <i class="fa-solid fa-circle-info mr-1.5" aria-hidden="true"></i>
            This picture is set to sit {{ wrap === 'behind' ? 'behind' : 'in front of' }} the text. Word lays that out when it opens the document; the editor shows the picture in place and marks it instead.
        </p>
    </div>
`,
});
