import { computed, defineComponent, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

/**
 * A workbook, edited as a grid.
 *
 * This is `RichTextEditor`'s opposite number and it is built on the same two
 * rules, because they are the rules that keep an editor honest rather than
 * rules about documents.
 *
 * **Nothing is offered that the round trip cannot keep.** Every control here
 * writes a property `App\Support\EditorGrid` admits and
 * `App\Services\Documents\SpreadsheetConverter` both writes into a workbook
 * and reads back out of the workbook it just wrote. That is why there is one
 * hairline box rather than a border palette, nine named number formats rather
 * than a code box, and no rotation, no indent and no conditional formatting:
 * each of those is something the writer can emit and the reader will not hand
 * back, which makes it formatting somebody applies, autosaves, and silently
 * loses.
 *
 * **Nothing here evaluates a formula.** The answers arrive from the server on
 * the way back from the autosave, computed by the library that will write the
 * file. A second evaluator in the browser is a second implementation of
 * Excel's function library, and it would disagree with the first the moment
 * either was extended — silently, because a number looks like a number. So a
 * formula typed here shows its last answer until the next autosave answers it,
 * and the status line says when that is pending.
 *
 * ## What the model is
 *
 * The JSON `EditorGrid` describes, verbatim: sheets, each with a name, a row
 * and column count, a sparse map of cells keyed `A1`, column widths and row
 * heights by index, merged ranges and a frozen flag. Sparse because a sheet
 * is 2,000 by 64 and a document fills a few hundred cells of it — a dense
 * array would put megabytes of nulls through the draft column every two
 * seconds.
 */

const MAX_UNDO = 60;

/** `A`, `AB`, `ZZ` from a zero-based column index. */
const letters = (index) => {
    let out = '';

    for (let n = index + 1; n > 0; n = Math.floor((n - 1) / 26)) {
        out = String.fromCharCode(65 + ((n - 1) % 26)) + out;
    }

    return out;
};

/** A zero-based column index from `A`, `AB`, `ZZ`. */
const columnOf = (text) => {
    let index = 0;

    for (const letter of text.toUpperCase()) index = index * 26 + (letter.charCodeAt(0) - 64);

    return index - 1;
};

const address = (row, column) => `${letters(column)}${row + 1}`;

const parseAddress = (text) => {
    const at = /^([A-Z]{1,3})([0-9]{1,5})$/.exec(String(text).toUpperCase());

    return at === null ? null : { row: Number(at[2]) - 1, column: columnOf(at[1]) };
};

/** A range `A1:B2` as a normalised rectangle of zero-based indices. */
const parseRange = (text) => {
    const [from, to] = String(text).split(':').map(parseAddress);

    if (! from || ! to) return null;

    return {
        top: Math.min(from.row, to.row),
        left: Math.min(from.column, to.column),
        bottom: Math.max(from.row, to.row),
        right: Math.max(from.column, to.column),
    };
};

const rangeText = (box) => `${address(box.top, box.left)}:${address(box.bottom, box.right)}`;

/**
 * The nine named formats, drawn.
 *
 * A likeness and not the file: the authority is the format code PhpSpreadsheet
 * writes into the workbook, and this is what the same cell looks like on this
 * screen. That is the same arrangement the Word editor's page is — a drawing
 * of a document, not a print preview — and it is why the list of names lives
 * in PHP and only the drawing of them lives here.
 */
const draw = (value, format) => {
    if (value === null || value === undefined || value === '') return '';

    const number = typeof value === 'number' ? value : Number(value);
    const numeric = value !== true && value !== false && Number.isFinite(number);

    switch (format) {
        case 'number':
            return numeric ? number.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : String(value);
        case 'integer':
            return numeric ? number.toLocaleString(undefined, { maximumFractionDigits: 0 }) : String(value);
        case 'peso':
            return numeric ? `₱${number.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}` : String(value);
        case 'percent':
            return numeric ? `${(number * 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}%` : String(value);
        default:
            return String(value);
    }
};

/**
 * One palette, for text and for fill alike.
 *
 * It was two lists of ten — dark inks for text, pale tints for fill — and the
 * split was the whole problem: a fill offered ten pale washes and no way to
 * reach any other colour, so a heading on a dark band was something the grid
 * simply could not express. Nothing in the file justifies the division, since
 * `EditorGrid::colour()` admits any `#rrggbb` for either, and the office knows
 * perfectly well which of these to put behind white text.
 *
 * A grid and not a picker, for the reason the typefaces are a list rather than
 * a text box: every value here is one the round trip keeps, named in one place.
 * Greys across the top, then ten hues at five strengths.
 */
const PALETTE = [
    ['#ffffff', '#f8fafc', '#e2e8f0', '#cbd5e1', '#94a3b8', '#64748b', '#475569', '#334155', '#1e293b', '#0f172a'],
    ['#fee2e2', '#ffedd5', '#fef3c7', '#fef9c3', '#dcfce7', '#d1fae5', '#cffafe', '#dbeafe', '#ede9fe', '#fce7f3'],
    ['#fca5a5', '#fdba74', '#fcd34d', '#fde047', '#86efac', '#6ee7b7', '#67e8f9', '#93c5fd', '#c4b5fd', '#f9a8d4'],
    ['#ef4444', '#f97316', '#f59e0b', '#eab308', '#22c55e', '#10b981', '#06b6d4', '#3b82f6', '#8b5cf6', '#ec4899'],
    ['#b91c1c', '#c2410c', '#b45309', '#a16207', '#15803d', '#047857', '#0e7490', '#07559e', '#6d28d9', '#be185d'],
    ['#7f1d1d', '#7c2d12', '#78350f', '#713f12', '#14532d', '#064e3b', '#164e63', '#043d78', '#4c1d95', '#831843'],
];

const FORMAT_LABELS = {
    general: 'General',
    number: 'Number',
    integer: 'Whole number',
    peso: 'Peso',
    percent: 'Percent',
    date: 'Date',
    datetime: 'Date and time',
    time: 'Time',
    text: 'Text',
};

export default defineComponent({
    name: 'SheetEditor',
    props: {
        modelValue: { type: String, default: '' },
        vocabulary: { type: Object, default: () => ({ families: [], sizes: [], formats: [] }) },
        /** The server's answers to this grid's formulas, by sheet and address. */
        values: { type: Object, default: () => ({}) },
        /** True while answers for the current edit have not come back yet. */
        calculating: { type: Boolean, default: false },
    },
    emits: ['update:modelValue'],
    setup(props, { emit }) {
        const blank = () => ({
            sheets: [{ name: 'Sheet1', rows: 40, columns: 12, cells: {}, widths: {}, heights: {}, merges: [], frozen: false }],
            active: 0,
        });

        const read = (text) => {
            try {
                const parsed = JSON.parse(text || '');

                return Array.isArray(parsed?.sheets) && parsed.sheets.length > 0 ? parsed : blank();
            } catch {
                return blank();
            }
        };

        const book = ref(read(props.modelValue));
        const undoStack = [];
        const redoStack = [];

        /*
         * The model is re-read only when the page replaces it wholesale — a
         * discarded draft, a committed version. Re-reading on every emit would
         * rebuild the grid under the caret on each keystroke, which loses the
         * selection and the cell being typed into.
         */
        let outgoing = '';

        watch(() => props.modelValue, (value) => {
            if (value !== outgoing) {
                book.value = read(value);
                active.value = { row: 0, column: 0 };
                anchor.value = { row: 0, column: 0 };
            }
        });

        const publish = () => {
            outgoing = JSON.stringify(book.value);
            emit('update:modelValue', outgoing);
        };

        /**
         * Every change goes through here, which is what makes undo possible
         * at all and what keeps the parent's dirty flag honest: one snapshot
         * before, one publish after, no exceptions.
         */
        const mutate = (change) => {
            undoStack.push(JSON.stringify(book.value));

            if (undoStack.length > MAX_UNDO) undoStack.shift();

            redoStack.length = 0;
            change();
            publish();
        };

        const undo = () => {
            const previous = undoStack.pop();

            if (previous === undefined) return;

            redoStack.push(JSON.stringify(book.value));
            book.value = JSON.parse(previous);
            publish();
        };

        const redo = () => {
            const next = redoStack.pop();

            if (next === undefined) return;

            undoStack.push(JSON.stringify(book.value));
            book.value = JSON.parse(next);
            publish();
        };

        // ------------------------------------------------------------- sheets

        const sheet = computed(() => book.value.sheets[book.value.active] ?? book.value.sheets[0]);

        const selectSheet = (index) => {
            book.value.active = index;
            active.value = { row: 0, column: 0 };
            anchor.value = { row: 0, column: 0 };

            // The band is a scroll position, and the position held over from
            // the sheet being left means nothing on the one being opened.
            if (gridEl.value) {
                gridEl.value.scrollTop = 0;
                gridEl.value.scrollLeft = 0;
            }

            scrollTop.value = 0;
            scrollLeft.value = 0;
            publish();
        };

        const addSheet = () => {
            if (book.value.sheets.length >= (props.vocabulary.max_sheets ?? 12)) return;

            mutate(() => {
                const taken = book.value.sheets.map((one) => one.name.toLowerCase());
                let n = book.value.sheets.length + 1;

                while (taken.includes(`sheet${n}`)) n += 1;

                book.value.sheets.push({
                    name: `Sheet${n}`, rows: 40, columns: 12, cells: {}, widths: {}, heights: {}, merges: [], frozen: false,
                });
                book.value.active = book.value.sheets.length - 1;
            });
        };

        const renaming = ref(null);
        const renameDraft = ref('');

        const startRename = (index) => {
            renaming.value = index;
            renameDraft.value = book.value.sheets[index].name;
        };

        const finishRename = () => {
            const index = renaming.value;

            renaming.value = null;

            if (index === null) return;

            const name = renameDraft.value.replace(/[[\]:*?/\\]+/g, ' ').trim().slice(0, 31);

            if (name === '' || name === book.value.sheets[index].name) return;

            mutate(() => {
                book.value.sheets[index].name = name;
            });
        };

        /*
         * A sheet is removed only when it is not the last one. A workbook with
         * no sheets is not a workbook Excel will open, and the refusal is the
         * button being absent rather than an error after the fact.
         */
        const removeSheet = (index) => {
            if (book.value.sheets.length < 2) return;

            mutate(() => {
                book.value.sheets.splice(index, 1);
                book.value.active = Math.max(0, Math.min(book.value.active, book.value.sheets.length - 1));
            });
        };

        // ---------------------------------------------------------- selection

        const active = ref({ row: 0, column: 0 });
        const anchor = ref({ row: 0, column: 0 });
        const dragging = ref(false);

        const box = computed(() => ({
            top: Math.min(anchor.value.row, active.value.row),
            left: Math.min(anchor.value.column, active.value.column),
            bottom: Math.max(anchor.value.row, active.value.row),
            right: Math.max(anchor.value.column, active.value.column),
        }));

        const inSelection = (row, column) => row >= box.value.top && row <= box.value.bottom
            && column >= box.value.left && column <= box.value.right;

        /*
         * The headings a selection spans.
         *
         * They used to mark the active cell's row and column alone, which on
         * a block says the wrong thing twice: it reports one cell where a
         * range is selected, and it is the *corner* of the range it reports,
         * so the heading moves to the far end as the drag is made. Marking
         * what the selection covers is the readout people actually use to
         * check they have the right block before applying something to it.
         */
        const rowSelected = (row) => row >= box.value.top && row <= box.value.bottom;
        const columnSelected = (column) => column >= box.value.left && column <= box.value.right;

        const selectionLabel = computed(() => (
            box.value.top === box.value.bottom && box.value.left === box.value.right
                ? address(active.value.row, active.value.column)
                : rangeText(box.value)
        ));

        /** Every address the selection covers, for a change applied to all of it. */
        const selected = () => {
            const out = [];

            for (let row = box.value.top; row <= box.value.bottom; row++) {
                for (let column = box.value.left; column <= box.value.right; column++) {
                    out.push(address(row, column));
                }
            }

            return out;
        };

        /**
         * Raise the sheet's own extent to take in a cell.
         *
         * The grid is drawn larger than the document (see `rowCount`), so a
         * write can land past the end of what the file holds. This is the one
         * place that difference is closed, and it is called from the writes
         * themselves rather than from the drawing: putting something in a cell
         * is what makes that cell part of the document, where looking at it is
         * not. It only ever grows, because narrowing an extent would throw
         * away whatever sits beyond it.
         */
        const cover = (row, column) => {
            sheet.value.rows = Math.max(
                sheet.value.rows,
                Math.min(props.vocabulary.max_rows ?? 2000, row + 1),
            );

            sheet.value.columns = Math.max(
                sheet.value.columns,
                Math.min(props.vocabulary.max_columns ?? 64, column + 1),
            );
        };

        // -------------------------------------------------------------- cells

        const cellAt = (at) => sheet.value.cells[at] ?? null;
        const activeCell = computed(() => cellAt(address(active.value.row, active.value.column)));

        const answerFor = (at) => {
            const answers = props.values?.[sheet.value.name];

            return answers && Object.prototype.hasOwnProperty.call(answers, at) ? answers[at] : undefined;
        };

        /** What a cell holds, for the formula bar and for editing. */
        const held = (at) => {
            const cell = cellAt(at);

            if (cell === null) return '';
            if (cell.f !== undefined) return cell.f;
            if (cell.v === undefined || cell.v === null) return '';

            return typeof cell.v === 'number' && cell.s?.nf === 'percent'
                ? `${cell.v * 100}%`
                : String(cell.v);
        };

        /**
         * Write what somebody typed into a cell.
         *
         * **A formula is what begins with `=` and nothing else is**, which is
         * the same distinction the file itself makes — so a cell holding the
         * literal text `=rate x hours` is kept as text by typing it after a
         * leading apostrophe, exactly as a spreadsheet has always done.
         *
         * A bare number is stored as a number, because a column of numbers
         * stored as text is a column that will not sum, and that failure is
         * invisible until somebody puts a total under it.
         */
        const writeCell = (at, typed) => {
            const existing = cellAt(at);
            const style = existing?.s;
            const text = String(typed ?? '');
            const where = parseAddress(at);

            // Clearing a cell is not a reason to grow: it leaves nothing there.
            if (text !== '' && where !== null) cover(where.row, where.column);

            if (text === '') {
                if (style === undefined) delete sheet.value.cells[at];
                else sheet.value.cells[at] = { s: style };

                return;
            }

            if (text.startsWith('=')) {
                sheet.value.cells[at] = style === undefined ? { f: text } : { f: text, s: style };

                return;
            }

            let value = text.startsWith("'") ? text.slice(1) : text;
            const next = style === undefined ? {} : { s: { ...style } };

            if (! text.startsWith("'")) {
                const percent = /^(-?[0-9]*\.?[0-9]+)\s*%$/.exec(text);

                if (percent !== null) {
                    value = Number(percent[1]) / 100;
                    next.s = { ...(next.s ?? {}), nf: 'percent' };
                } else if (next.s?.nf !== 'text' && text.trim() !== '' && Number.isFinite(Number(text))) {
                    value = Number(text);
                }
            }

            sheet.value.cells[at] = { v: value, ...next };
        };

        // ------------------------------------------------------------ editing

        const editing = ref(null);
        const buffer = ref('');
        const gridEl = ref(null);

        const beginEdit = (row, column, seed = null) => {
            editing.value = { row, column };
            buffer.value = seed === null ? held(address(row, column)) : seed;

            nextTick(() => {
                const input = gridEl.value?.querySelector('[data-cell-input]');

                input?.focus();

                if (seed === null) input?.select();
            });
        };

        const endEdit = (keep = true, move = 'down') => {
            if (editing.value === null) return;

            const { row, column } = editing.value;
            const typed = buffer.value;

            editing.value = null;

            if (keep) {
                mutate(() => writeCell(address(row, column), typed));
            }

            if (move === 'down') step(1, 0);
            if (move === 'right') step(0, 1);

            focusGrid();
        };

        const focusGrid = () => nextTick(() => gridEl.value?.focus());

        const step = (rows, columns, extend = false) => {
            const row = Math.max(0, Math.min(active.value.row + rows, rowCount.value - 1));
            const column = Math.max(0, Math.min(active.value.column + columns, columnCount.value - 1));

            active.value = { row, column };

            if (! extend) anchor.value = { row, column };

            reveal();
        };

        const pick = (row, column, event) => {
            if (editing.value !== null) endEdit(true, 'none');

            active.value = { row, column };

            if (! event?.shiftKey) anchor.value = { row, column };

            dragging.value = true;

            /*
             * The pointer is captured for the length of the drag, which is
             * what makes "press and sweep" actually select a block.
             *
             * Without it the selection was grown by a `pointerenter` on each
             * cell crossed, and that is only true of a pointer moving gently
             * across a grid that is holding still. A fast sweep skips cells
             * outright; crossing the sticky row-number column, the heading
             * row or the edge of the pane leaves the gap unaccounted for;
             * and — the one people actually hit — releasing the button
             * anywhere outside the scroll pane never reached the `pointerup`
             * that ends the drag, so the grid went on selecting under a
             * pointer with nothing held down. That reads as a selection that
             * will not stay put, which is indistinguishable from one that
             * will not start.
             *
             * Captured, every move is delivered here wherever it happens and
             * the release is guaranteed, so the drag has one beginning and
             * one end. Touch is deliberately left out: a press and drag on a
             * touch screen is how the grid is scrolled, and capturing it
             * would trade a scroll everybody needs for a selection gesture
             * that has no modifier to distinguish it.
             */
            if (event && event.pointerType !== 'touch' && gridEl.value?.setPointerCapture) {
                try {
                    gridEl.value.setPointerCapture(event.pointerId);
                } catch {
                    // A pointer that has already been released or captured
                    // elsewhere; the drag simply falls back to pointerenter.
                }
            }
        };

        const extendTo = (row, column) => {
            if (! dragging.value) return;
            if (row === active.value.row && column === active.value.column) return;

            active.value = { row, column };
        };

        /**
         * The cell under the pointer, during a drag.
         *
         * Hit-tested rather than taken from the event's target, because the
         * target of a captured pointer is the element that captured it — the
         * scroll pane — for the whole drag.
         */
        const dragTo = (event) => {
            if (! dragging.value) return;

            /*
             * A button that is no longer held ends the drag, whatever else
             * was missed. `pointerup` can be lost to a context menu, a
             * dropped capture or a window that took the focus mid-gesture,
             * and the cost of missing it is the stuck state above — so the
             * drag is also ended by the one fact that cannot be missed.
             */
            if ((event.buttons & 1) === 0) {
                dragging.value = false;

                return;
            }

            const under = document.elementFromPoint(event.clientX, event.clientY)?.closest('[data-cell]');

            if (! under) return;

            extendTo(Number(under.dataset.row), Number(under.dataset.column));
        };

        /*
         * The capture is released here rather than left to the browser.
         *
         * It is released implicitly at `pointerup` anyway, and `click` and
         * `dblclick` are dispatched after that — so double-click-to-edit is
         * safe either way. Doing it explicitly is what makes that true of
         * every ending rather than only the ordinary one: a `pointercancel`
         * from a context menu or a gesture the system took over leaves the
         * capture in place, and a grid still holding the pointer sends the
         * next click somewhere nobody aimed it.
         */
        const endDrag = (event) => {
            dragging.value = false;

            const el = gridEl.value;
            const id = event?.pointerId;

            if (el && id !== undefined && el.hasPointerCapture?.(id)) {
                try {
                    el.releasePointerCapture(id);
                } catch {
                    // Already released; nothing to undo.
                }
            }
        };

        /**
         * The keyboard, which is most of how a grid is actually used.
         *
         * Typing a printable character begins an edit seeded with it, which is
         * the behaviour every spreadsheet has and the one thing whose absence
         * makes a grid feel broken.
         */
        const onKey = (event) => {
            if (editing.value !== null) return;

            const extend = event.shiftKey;

            switch (event.key) {
                case 'ArrowUp': step(-1, 0, extend); break;
                case 'ArrowDown': step(1, 0, extend); break;
                case 'ArrowLeft': step(0, -1, extend); break;
                case 'ArrowRight': step(0, 1, extend); break;
                case 'Tab': step(0, event.shiftKey ? -1 : 1); break;
                case 'Enter': beginEdit(active.value.row, active.value.column); break;
                case 'F2': beginEdit(active.value.row, active.value.column); break;
                case 'Delete':
                case 'Backspace':
                    mutate(() => selected().forEach((at) => writeCell(at, '')));
                    break;
                case 'Home': active.value = { row: active.value.row, column: 0 }; anchor.value = active.value; reveal(); break;
                default:
                    if (event.ctrlKey || event.metaKey) {
                        if (event.key === 'z') { undo(); break; }
                        if (event.key === 'y') { redo(); break; }

                        return;
                    }

                    if (event.key.length !== 1) return;

                    beginEdit(active.value.row, active.value.column, event.key);
                    break;
            }

            event.preventDefault();
        };

        // ----------------------------------------------------------- the tools

        /** A style change, applied to everything selected. */
        const restyle = (change) => mutate(() => {
            selected().forEach((at) => {
                const cell = sheet.value.cells[at] ?? {};
                const style = { ...(cell.s ?? {}) };

                change(style);

                Object.keys(style).forEach((key) => {
                    if (style[key] === false || style[key] === null || style[key] === undefined) delete style[key];
                });

                if (Object.keys(style).length === 0) {
                    if (cell.v === undefined && cell.f === undefined) delete sheet.value.cells[at];
                    else { delete cell.s; sheet.value.cells[at] = cell; }

                    return;
                }

                const where = parseAddress(at);

                if (where !== null) cover(where.row, where.column);

                sheet.value.cells[at] = { ...cell, s: style };
            });
        });

        const styleOf = computed(() => activeCell.value?.s ?? {});

        /*
         * The colour palettes are drawn in a layer of their own rather than
         * inside the ribbon.
         *
         * The ribbon is one row that scrolls sideways, and a box that scrolls
         * on one axis clips on both — there is no such thing in CSS as a strip
         * that scrolls horizontally and lets a panel hang out of the bottom of
         * it. So the panel is teleported to the page and placed against the
         * button's own rectangle, which is also what puts it above the formula
         * bar: the bar comes later in the document and would otherwise paint
         * over anything the ribbon contains, whatever its z-index.
         */
        const palette = ref(null);
        const paletteAt = ref({ left: 0, top: 0 });

        const openPalette = (which, event) => {
            if (palette.value === which) {
                palette.value = null;

                return;
            }

            const at = event.currentTarget.getBoundingClientRect();

            paletteAt.value = {
                left: Math.max(8, Math.min(at.left, globalThis.innerWidth - 272)),
                top: at.bottom + 4,
            };
            palette.value = which;
        };

        const paint = (key, value) => {
            palette.value = null;
            setStyle(key, value);
        };
        const toggle = (key) => restyle((style) => { style[key] = ! style[key]; });
        const setStyle = (key, value) => restyle((style) => { style[key] = value === '' ? undefined : value; });

        const alignTo = (value) => restyle((style) => {
            style.a = style.a === value ? undefined : value;
        });

        /**
         * Merge, which is a property of the sheet rather than of a cell.
         *
         * Only the top-left cell's contents survive, which is what a merge
         * means everywhere else and is why the button says "Merge" rather than
         * "Join": the others are cleared here rather than quietly left in the
         * file where nothing would ever show them again.
         */
        const merged = computed(() => sheet.value.merges ?? []);

        /*
         * The merges, parsed once per change rather than once per cell asking.
         *
         * `mergeAt()` parsed every range with a regex on each call, and it is
         * asked three times about every cell the grid draws — so a sheet of a
         * few thousand cells re-parsed the same handful of ranges tens of
         * thousands of times, on every render. Which ranges a sheet has is a
         * property of the sheet, not of the cell enquiring.
         */
        const mergeRanges = computed(() => merged.value.map(parseRange).filter((range) => range !== null));

        const mergeAt = (row, column) => mergeRanges.value.find(
            (range) => row >= range.top && row <= range.bottom && column >= range.left && column <= range.right,
        ) ?? null;

        const isMergedAway = (row, column) => {
            const range = mergeAt(row, column);

            return range !== null && (range.top !== row || range.left !== column);
        };

        const spanAt = (row, column) => {
            const range = mergeAt(row, column);

            return range === null
                ? { rowspan: 1, colspan: 1 }
                : { rowspan: range.bottom - range.top + 1, colspan: range.right - range.left + 1 };
        };

        const canMerge = computed(() => box.value.top !== box.value.bottom || box.value.left !== box.value.right);
        const canUnmerge = computed(() => mergeAt(active.value.row, active.value.column) !== null);

        const mergeSelection = () => {
            if (! canMerge.value) return;

            mutate(() => {
                const range = rangeText(box.value);
                const keep = address(box.value.top, box.value.left);

                selected().forEach((at) => {
                    if (at !== keep) delete sheet.value.cells[at];
                });

                sheet.value.merges = [
                    ...merged.value.filter((one) => {
                        const other = parseRange(one);

                        return other === null || other.bottom < box.value.top || other.top > box.value.bottom
                            || other.right < box.value.left || other.left > box.value.right;
                    }),
                    range,
                ];
            });
        };

        const unmergeSelection = () => mutate(() => {
            sheet.value.merges = merged.value.filter((one) => {
                const range = parseRange(one);

                return range === null || ! (active.value.row >= range.top && active.value.row <= range.bottom
                    && active.value.column >= range.left && active.value.column <= range.right);
            });
        });

        /**
         * Inserting and deleting a row or a column, which is the one operation
         * that rewrites every address below or to the right of it.
         *
         * Formulas are **not** rewritten, and the editor says so: a formula is
         * text in a cell, and moving the cells a formula points at without
         * understanding the formula is how a total silently starts summing the
         * wrong column. Excel can do it because Excel parses formulas; this
         * does not, and the honest answer is to leave them exactly as typed.
         */
        const shift = (axis, from, delta) => {
            const cells = {};

            Object.entries(sheet.value.cells).forEach(([at, cell]) => {
                const parsed = parseAddress(at);

                if (parsed === null) return;

                const index = axis === 'row' ? parsed.row : parsed.column;

                if (index < from) {
                    cells[at] = cell;

                    return;
                }

                if (delta < 0 && index < from - delta) return;

                const row = axis === 'row' ? parsed.row + delta : parsed.row;
                const column = axis === 'column' ? parsed.column + delta : parsed.column;

                if (row >= 0 && column >= 0) cells[address(row, column)] = cell;
            });

            sheet.value.cells = cells;
            sheet.value.merges = [];
        };

        const insertRow = () => mutate(() => {
            shift('row', active.value.row, 1);
            sheet.value.rows = Math.min(props.vocabulary.max_rows ?? 2000, sheet.value.rows + 1);
        });

        const deleteRow = () => mutate(() => {
            shift('row', active.value.row, -1);
            sheet.value.rows = Math.max(1, sheet.value.rows - 1);
        });

        const insertColumn = () => mutate(() => {
            shift('column', active.value.column, 1);
            sheet.value.columns = Math.min(props.vocabulary.max_columns ?? 64, sheet.value.columns + 1);
        });

        const deleteColumn = () => mutate(() => {
            shift('column', active.value.column, -1);
            sheet.value.columns = Math.max(1, sheet.value.columns - 1);
        });

        const toggleFreeze = () => mutate(() => {
            sheet.value.frozen = ! sheet.value.frozen;
        });

        /** A total under the selection, which is the one formula worth a button. */
        const sumSelection = () => {
            if (box.value.top === box.value.bottom && box.value.left === box.value.right) return;

            mutate(() => {
                for (let column = box.value.left; column <= box.value.right; column++) {
                    const at = address(box.value.bottom + 1, column);
                    const range = `${address(box.value.top, column)}:${address(box.value.bottom, column)}`;

                    writeCell(at, `=SUM(${range})`);
                }

                sheet.value.rows = Math.max(sheet.value.rows, box.value.bottom + 2);
            });
        };

        // ------------------------------------------------------------- widths

        const widthOf = (column) => sheet.value.widths?.[column] ?? props.vocabulary.default_width ?? 104;
        const heightOf = (row) => sheet.value.heights?.[row] ?? props.vocabulary.default_height ?? 26;

        let resizing = null;

        const startResize = (column, event) => {
            resizing = { column, from: event.clientX, width: widthOf(column) };

            window.addEventListener('pointermove', onResize);
            window.addEventListener('pointerup', endResize, { once: true });
            event.preventDefault();
        };

        const onResize = (event) => {
            if (resizing === null) return;

            const min = props.vocabulary.min_width ?? 24;
            const max = props.vocabulary.max_width ?? 600;
            const width = Math.max(min, Math.min(max, resizing.width + (event.clientX - resizing.from)));

            sheet.value.widths = { ...(sheet.value.widths ?? {}), [resizing.column]: Math.round(width) };
        };

        const endResize = () => {
            window.removeEventListener('pointermove', onResize);

            if (resizing !== null) {
                cover(0, resizing.column);
                resizing = null;
                publish();
            }
        };

        // ------------------------------------------------------------ drawing

        /**
         * One cell, drawn.
         *
         * This is reached from `view` and never from the template, which is
         * the whole of the difference. The template used to call four of these
         * per cell, each allocating a fresh object or array, and a render
         * happens on every keystroke — the cell being typed into lives in the
         * same template as the grid — so a sheet of a few thousand cells paid
         * for its entire drawing on each character typed. The drawing is a
         * computed now: a keystroke reuses it untouched, and only a change to
         * the sheet itself rebuilds it.
         */
        const describe = (row, column) => {
            const at = address(row, column);
            const cell = cellAt(at);
            const style = cell?.s ?? {};
            const answered = cell?.f === undefined ? undefined : answerFor(at);
            const value = answered === undefined ? cell?.v : answered;
            const numeric = typeof value === 'number';
            const span = spanAt(row, column);

            const css = {
                height: `${heightOf(row)}px`,
                textAlign: style.a ?? (numeric ? 'right' : 'left'),
                verticalAlign: style.va === 'top' ? 'top' : (style.va === 'middle' ? 'middle' : 'bottom'),
            };

            if (style.ff) css.fontFamily = style.ff;
            if (style.fs) css.fontSize = `${style.fs}px`;
            if (style.c) css.color = style.c;
            if (style.bg) css.backgroundColor = style.bg;
            if (style.b) css.fontWeight = '700';
            if (style.i) css.fontStyle = 'italic';
            if (style.wrap) { css.whiteSpace = 'pre-wrap'; css.wordBreak = 'break-word'; }

            const lines = [];

            if (style.u) lines.push('underline');
            if (style.st) lines.push('line-through');

            if (lines.length > 0) css.textDecoration = lines.join(' ');

            return {
                at,
                row,
                column,
                text: cell === null ? '' : draw(value, style.nf ?? 'general'),
                css,
                border: style.border ? 'border border-slate-400' : 'border-r border-b border-slate-200',
                rowspan: span.rowspan,
                colspan: span.colspan,
            };
        };

        /*
         * The grid is drawn larger than the document holds, and the extra is
         * blank space to write into rather than content.
         *
         * Asking for twenty more rows is asking the application to do the one
         * thing it already knows it needs: a reader at the bottom of a sheet
         * wants somewhere to carry on, every time, and a button is that answer
         * given once per twenty rows. So the runway is kept ahead of the
         * scroll instead, and nobody asks.
         *
         * It is a *view* and never a change to the document. Scrolling writes
         * no draft, marks nothing dirty and commits no larger workbook — the
         * stored extent rises only where something is actually put in one of
         * those cells, which is `cover()`'s job. The alternative, growing
         * `sheet.rows` on a scroll, would make reading a file an edit of it:
         * an autosave fired by looking, and a committed version differing from
         * its predecessor by two thousand empty rows.
         *
         * It only grows within a visit. A runway that shrank again when the
         * reader scrolled back up would take the ground out from under a
         * scroll already in progress, which reads as the sheet fighting them.
         */
        const RUNWAY_PX = 600;
        const HEADING_W = 48;

        const scrollTop = ref(0);
        const scrollLeft = ref(0);
        const viewport = ref(720);
        const viewportWidth = ref(960);

        /*
         * Measured over the stored extent alone, so the count below cannot
         * feed itself: the drawn extent depends on where the document ends,
         * and where the document ends does not depend on what is drawn.
         */
        const contentHeight = computed(() => {
            let y = 0;

            for (let row = 0; row < sheet.value.rows; row++) y += heightOf(row);

            return y;
        });

        const contentWidth = computed(() => {
            let x = 0;

            for (let column = 0; column < sheet.value.columns; column++) x += widthOf(column);

            return x;
        });

        /*
         * A blank row or column has no stored size, so the tail is measured at
         * the default — the size those rows will actually be drawn at.
         */
        const rowCount = computed(() => {
            const want = scrollTop.value + viewport.value + RUNWAY_PX;
            const height = props.vocabulary.default_height ?? 26;
            const spare = Math.max(0, Math.ceil((want - contentHeight.value) / height));

            return Math.max(1, Math.min(props.vocabulary.max_rows ?? 2000, sheet.value.rows + spare));
        });

        const columnCount = computed(() => {
            const want = scrollLeft.value + viewportWidth.value + RUNWAY_PX - HEADING_W;
            const width = props.vocabulary.default_width ?? 104;
            const spare = Math.max(0, Math.ceil((want - contentWidth.value) / width));

            return Math.max(1, Math.min(props.vocabulary.max_columns ?? 64, sheet.value.columns + spare));
        });

        const columns = computed(() => Array.from({ length: columnCount.value }, (_, index) => index));

        /*
         * The table is given its own width in pixels, and that is load-bearing
         * twice over rather than a tidy-up.
         *
         * `table-layout: fixed` applies only to a table whose width is *not*
         * auto; left auto, the browser falls back to the automatic algorithm
         * and the `<col>` widths become suggestions. Two things follow, and
         * both were visible. Column widths are then decided by the cells that
         * happen to be in the document — which, under virtualisation, is the
         * band currently scrolled into view, so every scroll re-measured the
         * sheet and the columns changed width under the reader. And the table
         * shrank to the pane instead of overflowing it, so there was no
         * horizontal scroll at all: the runway below reads a scroll position
         * that could never move, and no column was ever added.
         */
        const tableWidth = computed(
            () => columns.value.reduce((total, column) => total + widthOf(column), HEADING_W),
        );

        /** Where every row begins, in pixels, so a scroll position names a row. */
        const offsets = computed(() => {
            const count = rowCount.value;
            const out = new Array(count + 1);

            out[0] = 0;

            for (let row = 0; row < count; row++) out[row + 1] = out[row] + heightOf(row);

            return out;
        });

        const OVERSCAN = 8;

        /*
         * One update per frame. A scroll event fires far faster than a browser
         * paints, and each one of these moves the band, so taking them all
         * would re-render the grid several times for one flick of the wheel.
         */
        let queued = false;

        const onScroll = (event) => {
            const el = event.target;

            if (queued) return;

            queued = true;

            requestAnimationFrame(() => {
                queued = false;
                scrollTop.value = el.scrollTop;
                scrollLeft.value = el.scrollLeft;
                viewport.value = el.clientHeight;
                viewportWidth.value = el.clientWidth;
            });
        };

        /*
         * The viewport is measured rather than assumed. Guessing it low leaves
         * the bottom of a tall window blank until the first scroll, and
         * guessing it high draws rows nobody is looking at — and it changes
         * when the window is resized or a notice appears above the grid.
         */
        let watcher = null;

        onMounted(() => {
            const el = gridEl.value;

            if (! el) return;

            viewport.value = el.clientHeight;
            viewportWidth.value = el.clientWidth;

            if (typeof ResizeObserver === 'function') {
                watcher = new ResizeObserver(() => {
                    viewport.value = el.clientHeight;
                    viewportWidth.value = el.clientWidth;
                });

                watcher.observe(el);
            }
        });

        onBeforeUnmount(() => {
            watcher?.disconnect();
            window.removeEventListener('pointermove', onResize);
        });

        /** The row at a pixel offset, by bisection rather than by walking. */
        const rowAt = (y) => {
            const tops = offsets.value;
            let low = 0;
            let high = rowCount.value - 1;

            while (low < high) {
                const mid = (low + high + 1) >> 1;

                if (tops[mid] <= y) low = mid;
                else high = mid - 1;
            }

            return Math.max(0, low);
        };

        /**
         * The rows actually drawn.
         *
         * A sheet is up to 2,000 rows by 64 columns, and a browser asked to
         * lay out 128,000 table cells is a browser that has stopped answering
         * the keyboard. So only the rows in front of the reader are drawn,
         * with a few either side so a scroll never shows a gap, and the space
         * above and below is held open by one padding row each — which is what
         * keeps the scrollbar describing the whole sheet rather than the part
         * of it that happens to exist.
         *
         * The band is widened upward to the head of any merge it cuts through,
         * because a merged block is drawn by its top-left cell and a band
         * starting below that cell would lose the whole block.
         */
        const band = computed(() => {
            const count = rowCount.value;
            const first = Math.max(0, rowAt(scrollTop.value) - OVERSCAN);
            const last = Math.min(count - 1, rowAt(scrollTop.value + viewport.value) + OVERSCAN);
            let top = first;

            mergeRanges.value.forEach((range) => {
                if (range.top < top && range.bottom >= top) top = range.top;
            });

            return { top, bottom: Math.max(top, last) };
        });

        const view = computed(() => {
            const out = [];
            const all = columns.value;

            for (let row = band.value.top; row <= band.value.bottom; row++) {
                const cells = [];

                for (const column of all) {
                    if (isMergedAway(row, column)) continue;

                    cells.push(describe(row, column));
                }

                out.push({ row, height: heightOf(row), cells });
            }

            return out;
        });

        const padTop = computed(() => offsets.value[band.value.top]);

        const padBottom = computed(() => {
            const tops = offsets.value;

            const count = rowCount.value;

            return tops[count] - tops[Math.min(count, band.value.bottom + 1)];
        });

        /*
         * Keeping the active cell on screen is no longer the browser's job: a
         * cell outside the band is not in the document, so arrowing past the
         * edge would move the selection somewhere nothing is drawn.
         */
        const HEADING_PX = 28;

        const reveal = () => nextTick(() => {
            const el = gridEl.value;

            if (! el) return;

            const top = offsets.value[active.value.row];
            const bottom = top + heightOf(active.value.row);

            if (top - HEADING_PX < el.scrollTop) el.scrollTop = Math.max(0, top - HEADING_PX);
            else if (bottom > el.scrollTop + el.clientHeight) el.scrollTop = bottom - el.clientHeight;

            let left = HEADING_W;

            for (let column = 0; column < active.value.column; column++) left += widthOf(column);

            const right = left + widthOf(active.value.column);

            if (left - HEADING_W < el.scrollLeft) el.scrollLeft = Math.max(0, left - HEADING_W);
            else if (right > el.scrollLeft + el.clientWidth) el.scrollLeft = right - el.clientWidth;

            // Taken from the element rather than waiting for its scroll event,
            // because the cell just revealed has to be in the band before
            // anything goes looking for it to type into.
            scrollTop.value = el.scrollTop;
            scrollLeft.value = el.scrollLeft;
        });

        const formulaBar = computed({
            get: () => (editing.value === null ? held(address(active.value.row, active.value.column)) : buffer.value),
            set: (value) => {
                if (editing.value === null) beginEdit(active.value.row, active.value.column, value);
                else buffer.value = value;
            },
        });

        return {
            book, sheet, columns, letters, selectionLabel, HEADING_W,
            active, inSelection, rowSelected, columnSelected, pick, extendTo, dragTo, endDrag, dragging, onKey, gridEl,
            editing, buffer, beginEdit, endEdit, formulaBar,
            view, padTop, padBottom, onScroll, widthOf, startResize, tableWidth,
            styleOf, toggle, setStyle, alignTo, restyle,
            palette, paletteAt, openPalette, paint,
            canMerge, canUnmerge, mergeSelection, unmergeSelection,
            insertRow, deleteRow, insertColumn, deleteColumn,
            toggleFreeze, sumSelection, undo, redo,
            selectSheet, addSheet, removeSheet, renaming, renameDraft, startRename, finishRename,
            palettes: PALETTE, formatLabels: FORMAT_LABELS,
        };
    },
    template: `
    <div class="flex min-h-0 flex-1 flex-col overflow-hidden bg-white">
        <!-- The ribbon. One row, scrolling horizontally rather than wrapping,
             because a toolbar that grows a second row moves the grid down
             under the reader's hands. -->
        <div class="flex shrink-0 items-center gap-1 overflow-x-auto border-b border-slate-200 bg-slate-100 px-3 py-2">
            <button type="button" class="ribbon-key" title="Undo" aria-label="Undo" @click="undo">
                <i class="fa-solid fa-rotate-left" aria-hidden="true"></i>
            </button>
            <button type="button" class="ribbon-key" title="Redo" aria-label="Redo" @click="redo">
                <i class="fa-solid fa-rotate-right" aria-hidden="true"></i>
            </button>

            <span class="ribbon-split"></span>

            <select
                class="ribbon-select w-[8.5rem]"
                aria-label="Typeface"
                :value="styleOf.ff || ''"
                @change="setStyle('ff', $event.target.value)">
                <option value="">Default font</option>
                <option v-for="family in vocabulary.families" :key="family" :value="family">{{ family }}</option>
            </select>

            <select
                class="ribbon-select w-[4.5rem]"
                aria-label="Font size"
                :value="styleOf.fs || ''"
                @change="setStyle('fs', $event.target.value === '' ? '' : Number($event.target.value))">
                <option value="">11</option>
                <option v-for="size in vocabulary.sizes" :key="size" :value="size">{{ size }}</option>
            </select>

            <span class="ribbon-split"></span>

            <button type="button" class="ribbon-key" :class="{ 'ribbon-on': styleOf.b }" title="Bold" aria-label="Bold" @click="toggle('b')">
                <i class="fa-solid fa-bold" aria-hidden="true"></i>
            </button>
            <button type="button" class="ribbon-key" :class="{ 'ribbon-on': styleOf.i }" title="Italic" aria-label="Italic" @click="toggle('i')">
                <i class="fa-solid fa-italic" aria-hidden="true"></i>
            </button>
            <button type="button" class="ribbon-key" :class="{ 'ribbon-on': styleOf.u }" title="Underline" aria-label="Underline" @click="toggle('u')">
                <i class="fa-solid fa-underline" aria-hidden="true"></i>
            </button>
            <button type="button" class="ribbon-key" :class="{ 'ribbon-on': styleOf.st }" title="Strike-through" aria-label="Strike-through" @click="toggle('st')">
                <i class="fa-solid fa-strikethrough" aria-hidden="true"></i>
            </button>

            <span class="ribbon-split"></span>

            <!-- Colour is a palette and not a picker, for the reason the
                 typefaces are a list: every value here is one the file can
                 carry, and a picker invites one it cannot. -->
            <button
                type="button"
                class="ribbon-key"
                :class="{ 'ribbon-on': palette === 'c' }"
                title="Text colour"
                aria-label="Text colour"
                @click="openPalette('c', $event)">
                <i class="fa-solid fa-font" aria-hidden="true"></i>
                <span class="ribbon-ink" :style="{ backgroundColor: styleOf.c || '#0f172a' }"></span>
            </button>

            <button
                type="button"
                class="ribbon-key"
                :class="{ 'ribbon-on': palette === 'bg' }"
                title="Fill colour"
                aria-label="Fill colour"
                @click="openPalette('bg', $event)">
                <i class="fa-solid fa-fill-drip" aria-hidden="true"></i>
                <span class="ribbon-ink" :style="{ backgroundColor: styleOf.bg || '#ffffff' }"></span>
            </button>

            <span class="ribbon-split"></span>

            <button type="button" class="ribbon-key" :class="{ 'ribbon-on': styleOf.a === 'left' }" title="Align left" aria-label="Align left" @click="alignTo('left')">
                <i class="fa-solid fa-align-left" aria-hidden="true"></i>
            </button>
            <button type="button" class="ribbon-key" :class="{ 'ribbon-on': styleOf.a === 'center' }" title="Align centre" aria-label="Align centre" @click="alignTo('center')">
                <i class="fa-solid fa-align-center" aria-hidden="true"></i>
            </button>
            <button type="button" class="ribbon-key" :class="{ 'ribbon-on': styleOf.a === 'right' }" title="Align right" aria-label="Align right" @click="alignTo('right')">
                <i class="fa-solid fa-align-right" aria-hidden="true"></i>
            </button>
            <button type="button" class="ribbon-key" :class="{ 'ribbon-on': styleOf.va === 'middle' }" title="Centre vertically" aria-label="Centre vertically" @click="setStyle('va', styleOf.va === 'middle' ? '' : 'middle')">
                <i class="fa-solid fa-arrows-up-down" aria-hidden="true"></i>
            </button>
            <button type="button" class="ribbon-key" :class="{ 'ribbon-on': styleOf.wrap }" title="Wrap text" aria-label="Wrap text" @click="toggle('wrap')">
                <i class="fa-solid fa-text-width" aria-hidden="true"></i>
            </button>
            <button type="button" class="ribbon-key" :class="{ 'ribbon-on': styleOf.border }" title="Borders" aria-label="Borders" @click="toggle('border')">
                <i class="fa-solid fa-border-all" aria-hidden="true"></i>
            </button>

            <span class="ribbon-split"></span>

            <select
                class="ribbon-select w-[9rem]"
                aria-label="Number format"
                :value="styleOf.nf || 'general'"
                @change="setStyle('nf', $event.target.value === 'general' ? '' : $event.target.value)">
                <option v-for="format in vocabulary.formats" :key="format" :value="format">{{ formatLabels[format] || format }}</option>
            </select>

            <span class="ribbon-split"></span>

            <button type="button" class="ribbon-key" :disabled="! canMerge" title="Merge cells" aria-label="Merge cells" @click="mergeSelection">
                <i class="fa-solid fa-compress" aria-hidden="true"></i>
            </button>
            <button type="button" class="ribbon-key" :disabled="! canUnmerge" title="Unmerge" aria-label="Unmerge" @click="unmergeSelection">
                <i class="fa-solid fa-expand" aria-hidden="true"></i>
            </button>
            <button type="button" class="ribbon-key" title="Total the selection" aria-label="Total the selection" @click="sumSelection">
                <i class="fa-solid fa-calculator" aria-hidden="true"></i>
            </button>

            <span class="ribbon-split"></span>

            <button type="button" class="ribbon-key" title="Insert row above" aria-label="Insert row above" @click="insertRow">
                <i class="fa-solid fa-plus" aria-hidden="true"></i><i class="fa-solid fa-grip-lines ml-0.5 text-[0.6rem]" aria-hidden="true"></i>
            </button>
            <button type="button" class="ribbon-key" title="Delete this row" aria-label="Delete this row" @click="deleteRow">
                <i class="fa-solid fa-minus" aria-hidden="true"></i><i class="fa-solid fa-grip-lines ml-0.5 text-[0.6rem]" aria-hidden="true"></i>
            </button>
            <button type="button" class="ribbon-key" title="Insert column before" aria-label="Insert column before" @click="insertColumn">
                <i class="fa-solid fa-plus" aria-hidden="true"></i><i class="fa-solid fa-grip-lines-vertical ml-0.5 text-[0.6rem]" aria-hidden="true"></i>
            </button>
            <button type="button" class="ribbon-key" title="Delete this column" aria-label="Delete this column" @click="deleteColumn">
                <i class="fa-solid fa-minus" aria-hidden="true"></i><i class="fa-solid fa-grip-lines-vertical ml-0.5 text-[0.6rem]" aria-hidden="true"></i>
            </button>
            <button type="button" class="ribbon-key" :class="{ 'ribbon-on': sheet.frozen }" title="Freeze the header row" aria-label="Freeze the header row" @click="toggleFreeze">
                <i class="fa-solid fa-thumbtack" aria-hidden="true"></i>
            </button>
        </div>

        <!-- The formula bar: what the cell holds, which is not always what it
             shows. A formula's answer is drawn in the grid and the formula
             itself lives here, which is the one place it can be read and
             corrected. -->
        <div class="flex shrink-0 items-center gap-2 border-b border-slate-200 bg-white px-3 py-1.5">
            <span class="min-w-[5rem] rounded-md bg-slate-100 px-2 py-1 text-center text-xs font-bold text-slate-700">{{ selectionLabel }}</span>
            <i class="fa-solid fa-equals text-xs text-slate-400" aria-hidden="true"></i>
            <input
                v-model="formulaBar"
                class="min-w-0 flex-1 border-0 bg-transparent px-1 py-1 font-mono text-sm text-slate-900 focus:outline-none focus:ring-0"
                aria-label="Cell contents"
                spellcheck="false"
                @keydown.enter.prevent="endEdit(true, 'down')"
                @keydown.esc.prevent="endEdit(false, 'none')" />
            <span v-if="calculating" class="shrink-0 text-xs font-semibold text-amber-600">
                <i class="fa-solid fa-circle-notch fa-spin mr-1" aria-hidden="true"></i>Calculating
            </span>
        </div>

        <!-- The grid. One scrolling pane, with the headings sticky inside it
             so the column letters and row numbers stay put — a header outside
             the scroller cannot stay aligned with it at any width. -->
        <div
            ref="gridEl"
            tabindex="0"
            class="min-h-0 flex-1 overflow-auto bg-slate-50 focus:outline-none"
            @keydown="onKey"
            @scroll.passive="onScroll"
            @pointermove="dragTo"
            @pointerup="endDrag"
            @pointercancel="endDrag"
            @lostpointercapture="endDrag">
            <table
                class="border-collapse select-none text-sm"
                :style="{ tableLayout: 'fixed', width: tableWidth + 'px' }">
                <colgroup>
                    <col :style="{ width: HEADING_W + 'px' }" />
                    <col v-for="column in columns" :key="column" :style="{ width: widthOf(column) + 'px' }" />
                </colgroup>
                <thead>
                    <tr>
                        <th class="sticky left-0 top-0 z-30 h-7 border-b border-r border-slate-300 bg-slate-200"></th>
                        <th
                            v-for="column in columns"
                            :key="column"
                            class="sticky top-0 z-20 h-7 border-b border-r border-slate-300 px-1 text-center text-xs font-bold"
                            :class="columnSelected(column) ? 'bg-sky-200 text-[#07559e]' : 'bg-slate-200 text-slate-600'">
                            <span class="relative block">
                                {{ letters(column) }}
                                <span
                                    class="absolute -right-1 top-0 h-7 w-2 cursor-col-resize"
                                    @pointerdown="startResize(column, $event)"></span>
                            </span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <!-- The sheet above the band, held open so the scrollbar
                         still describes the whole of it. -->
                    <tr v-if="padTop > 0" :style="{ height: padTop + 'px' }">
                        <td :colspan="columns.length + 1"></td>
                    </tr>
                    <tr v-for="line in view" :key="line.row" :style="{ height: line.height + 'px' }">
                        <th
                            class="sticky left-0 z-10 w-12 border-b border-r border-slate-300 text-center text-xs font-bold"
                            :class="rowSelected(line.row) ? 'bg-sky-200 text-[#07559e]' : 'bg-slate-200 text-slate-600'">
                            {{ line.row + 1 }}
                        </th>
                        <!--
                            One class decides a cell's background, and that is
                            the fix rather than a tidy-up. bg-white sat in the
                            static class and bg-sky-50/70 in the bound one,
                            which is not a cascade a template controls: both
                            are plain utilities in the same layer, so which of
                            the two wins is decided by the order Tailwind
                            happens to emit them in — and bg-white won. The
                            range was being selected the whole time and the
                            formula bar said so; the cells simply never
                            changed colour, which reads as a drag that does
                            not work.

                            The active cell stays white inside the tint, as it
                            does in every spreadsheet: it is the one being
                            typed into, and a block with no gap in it cannot
                            say where that is.
                        -->
                        <td
                            v-for="cell in line.cells"
                            :key="cell.column"
                            class="relative overflow-hidden px-1 align-bottom"
                            :rowspan="cell.rowspan"
                            :colspan="cell.colspan"
                            :class="[
                                cell.border,
                                cell.row === active.row && cell.column === active.column
                                    ? 'bg-white outline outline-2 -outline-offset-2 outline-[#07559e]'
                                    : (inSelection(cell.row, cell.column) ? 'bg-sky-100' : 'bg-white'),
                            ]"
                            :style="cell.css"
                            data-cell
                            :data-row="cell.row"
                            :data-column="cell.column"
                            @pointerdown="pick(cell.row, cell.column, $event)"
                            @pointerenter="extendTo(cell.row, cell.column)"
                            @dblclick="beginEdit(cell.row, cell.column)">
                            <input
                                v-if="editing && editing.row === cell.row && editing.column === cell.column"
                                v-model="buffer"
                                data-cell-input
                                spellcheck="false"
                                class="absolute inset-0 z-10 w-full border-0 bg-white px-1 font-mono text-sm text-slate-900 focus:outline-none focus:ring-0"
                                @keydown.enter.prevent="endEdit(true, 'down')"
                                @keydown.tab.prevent="endEdit(true, 'right')"
                                @keydown.esc.prevent="endEdit(false, 'none')"
                                @blur="endEdit(true, 'none')" />
                            <span v-else class="block truncate">{{ cell.text }}</span>
                        </td>
                    </tr>
                    <tr v-if="padBottom > 0" :style="{ height: padBottom + 'px' }">
                        <td :colspan="columns.length + 1"></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- The sheet tabs, at the bottom where every spreadsheet puts them. -->
        <div class="flex shrink-0 items-center gap-1 overflow-x-auto border-t border-slate-200 bg-slate-100 px-3 py-1.5">
            <template v-for="(one, index) in book.sheets" :key="index">
                <input
                    v-if="renaming === index"
                    v-model="renameDraft"
                    class="w-32 rounded-md border border-[#07559e] px-2 py-1 text-xs font-semibold text-slate-900 focus:outline-none"
                    maxlength="31"
                    @keydown.enter.prevent="finishRename"
                    @keydown.esc.prevent="renaming = null"
                    @blur="finishRename" />
                <button
                    v-else
                    type="button"
                    class="group flex items-center gap-1.5 rounded-t-md border-b-2 px-3 py-1 text-xs font-semibold"
                    :class="index === book.active ? 'border-[#07559e] bg-white text-[#07559e]' : 'border-transparent text-slate-600 hover:bg-slate-200'"
                    @click="selectSheet(index)"
                    @dblclick="startRename(index)">
                    {{ one.name }}
                    <i
                        v-if="book.sheets.length > 1 && index === book.active"
                        class="fa-solid fa-xmark text-[0.65rem] text-slate-400 hover:text-rose-600"
                        role="button"
                        aria-label="Delete this sheet"
                        @click.stop="removeSheet(index)"></i>
                </button>
            </template>
            <button type="button" class="ribbon-key" title="Add a sheet" aria-label="Add a sheet" @click="addSheet">
                <i class="fa-solid fa-plus" aria-hidden="true"></i>
            </button>
            <span class="ml-auto hidden text-xs text-slate-500 sm:block">Double-click a tab to rename it</span>
        </div>

        <!-- The colour palettes, outside the ribbon that would clip them. A
             palette and not a picker, for the reason the typefaces are a list:
             every value here is one the file can carry. -->
        <Teleport to="body">
            <div v-if="palette !== null" class="fixed inset-0 z-40" @pointerdown="palette = null"></div>
            <div
                v-if="palette !== null"
                class="fixed z-50 w-64 rounded-xl border border-slate-200 bg-white p-2 shadow-lg"
                :style="{ left: paletteAt.left + 'px', top: paletteAt.top + 'px' }">
                <p class="px-1 pb-1.5 text-[0.65rem] font-bold uppercase tracking-[.14em] text-slate-500">
                    {{ palette === 'c' ? 'Text colour' : 'Fill colour' }}
                </p>
                <div v-for="(strip, index) in palettes" :key="index" class="mb-1 grid grid-cols-10 gap-1">
                    <button
                        v-for="colour in strip"
                        :key="colour"
                        type="button"
                        class="h-5 w-5 rounded border border-slate-200 transition hover:scale-110"
                        :style="{ backgroundColor: colour }"
                        :title="colour"
                        :aria-label="(palette === 'c' ? 'Text ' : 'Fill ') + colour"
                        @click="paint(palette, colour)"></button>
                </div>
                <button
                    type="button"
                    class="mt-1 w-full rounded-md px-2 py-1 text-xs font-semibold text-slate-600 hover:bg-slate-100"
                    @click="paint(palette, '')">
                    {{ palette === 'c' ? 'Default colour' : 'No fill' }}
                </button>
            </div>
        </Teleport>
    </div>
`,
});
