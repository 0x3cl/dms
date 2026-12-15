---
name: doctrack-design-system
description: "Use when writing or changing any page or component in this project's frontend — resources/js/pages/** or resources/js/components/**. Covers the inline-template .js convention, the brand tokens, the form field triad, the index/form/standalone page recipes, the dark-theme rule, the validated chart palette, the responsive rules that have already broken a screen here, and the conventions that are load-bearing rather than cosmetic. Activate before creating a page, adding a shared component, drawing a chart, styling a table or a row of buttons, or touching resources/css/app.css."
---

# DocTrack Design System

The full reference is `documentation/design-system.md`. This skill is the short form: what to do, and what will break if you do not.

## The convention that surprises people first

**Vue components are plain `.js` files, not `.vue` SFCs.** Every file in `resources/js/pages` and `resources/js/components` is:

```js
import { defineComponent } from 'vue';

export default defineComponent({
    name: 'Thing',
    props: { … },
    setup(props) { … return { … }; },
    template: `
    <div>…</div>
`,
});
```

`vite.config.js` aliases `vue` to `vue/dist/vue.esm-bundler.js` — the runtime **plus compiler** build — specifically so those backtick templates compile. Do not introduce a `.vue` file, and do not "fix" that alias.

Consequence: **a template error is a build-time failure**, not something an editor catches. Run `npm run build` after touching a template.

Two things inside that backtick string will break the build, both of which have:

- **A backtick in a comment or a string.** The template *is* a template literal, so
  `` `files.name` `` in an explanatory comment ends it. Write such a name plain.
- **An HTML comment between two attributes** of the same tag. Put it above the
  element.

Escapes are literal too: write an em dash, not `\u2014`.

## Load-bearing conventions

These are not style preferences. Breaking one breaks behaviour.

1. **`border-rose-500` marks an invalid input.** The global `router.on('error')` hook in `resources/js/app.js` scrolls to and focuses the first element carrying it. Rename it and validation stops taking the user to the problem.
2. **No `dark:` classes.** Dark mode is a `--color-*` variable remap under `html.dark` in `app.css`. A `dark:` class would be the only one in the codebase and would fight the remap.
3. **A standalone page's `<main>` needs `flex-1`.** `app.js` wraps every page in a `flex min-h-screen flex-col` column between the navbar and footer, and Vue cannot fall a class through onto an Inertia page's fragment root. Without it a short page leaves a white gap above the footer. `AdminShell` handles this; the landing and auth pages do it themselves.
4. **File downloads are plain links.** `accessFile`, `downloadQr` and the file-manager stream routes return file responses that an Inertia XHR visit cannot follow. Use `<a href>` or `window.location` — never `router.visit`. (There is no `receiveFile`: "Receive & download" was split, because taking a copy is something the server observes and a document arriving is something only the person can assert.)
5. **Card, panel, drawer and modal titles are `uppercase tracking-wide`.** Only `AdminShell`'s page `<h1>` and the landing hero are exempt.
6. **Flash keys are `success` and `error`, nothing else — answered differently.** `success` becomes a `ToastStack` toast (mounted in `app.js`, outside the page, so it survives the visit that raised it); `error` opens `AdminShell`'s `FeedbackModal`, because a refusal must block. Do not add a third key. Anything may `pushToast()` directly for an outcome that never reaches a flash. **A form with one field says its validation complaint in a toast too**, not under the field: the control's red ring already says which control, and a reserved line under a single input is empty almost all of the time. Multi-field forms keep their per-field messages — a toast cannot say which of eight fields it means.

## Tokens

Brand primary `#00aeef` (hover `#009bd8`), accent `#07559e` (hover `#043d78`). Page `bg-slate-50`, card `bg-white border-slate-200 shadow-sm`, row hover `hover:bg-sky-50/50`, active nav `bg-sky-100 text-[#07559e]`, error `text-rose-600`. Font is Poppins; icons are Font Awesome classes (`fa-solid fa-…`).

Radius: `rounded-lg` buttons/nav, `rounded-xl` `.field` inputs, `rounded-2xl` hero/auth cards, `rounded-3xl` modals, `rounded-full` badges. `Card` is square-cornered on purpose.

Eyebrow label above a heading: `text-xs font-bold uppercase tracking-[.18em] text-[#07559e]`.

## The field triad

Every form field, everywhere:

```html
<label>
    <span class="required-label text-sm font-semibold text-slate-700">Name</span>
    <input v-model="form.name" class="field" :class="{ 'border-rose-500': form.errors.name }" />
    <p v-if="form.errors.name" class="error">{{ form.errors.name }}</p>
</label>
```

`.field`, `.error` and `.required-label` are defined in `@layer base` in `app.css`. Drop `required-label` for an optional field.

## Page recipes

**Index** — copy `resources/js/pages/divisions/index.js`. `<Head>` → `<AdminShell active title>` → `<Card>` → eyebrow/`h2`/description → `<IndexControls>` → table in `overflow-x-auto` with a `min-w-[…]` and an empty-state row → `<Pagination>` → modals as siblings. Filter visits are `router.get(url, filters, { preserveScroll: true, preserveState: true, replace: true })` with a 350 ms debounce on search.

**Form** — copy `resources/js/pages/divisions/form.js`. **One component serves create and edit**, branching on a nullable model prop. Submit through `useConfirmSubmit` + `ConfirmActionModal`. Use `useForm`; Inertia's `<Form>` component is not used in this codebase. File uploads pass `forceFormData: true` and show `form.progress.percentage`.

**Row actions** — `RowActions`, icon-only, actions passed as data. Each carries `title` for the hover tooltip and `aria-label` for screen readers; never render icon + visible label in a table's Actions column.

**Delete** — a `ConfirmActionModal` on the index page. There are no separate delete pages.

## Before finishing

- [ ] `npm run build` passes
- [ ] Titles `uppercase tracking-wide`
- [ ] `.field` / `.error` / `.required-label` / `border-rose-500` used correctly
- [ ] No `dark:` classes
- [ ] Table has `overflow-x-auto`, a `min-w-[…]` and an empty state — and a
      `table-fixed` one **must** have the `min-w`
- [ ] Standalone page's `<main>` has `flex-1`
- [ ] Destructive action goes through `ConfirmActionModal`; one whose consequences
      reach people who are not on screen also asserts a server-issued code
- [ ] A chart's palette came from `--chart-*`, and a new one was run through the
      validator
- [ ] A new `data-tour` anchor has a tour step, and every step's anchor exists

## Responsive rules that have already broken a screen

1. **`table-fixed` needs a `min-w-[…]`.** Fixed column widths that total more than
   the viewport leave the flexible column a *negative* share: it collapses to
   nothing and its contents spill under the next cell's background, which a `<td>`
   does not clip. Give the table a floor and let the `overflow-x-auto` wrapper
   scroll. Auto-layout tables shrink gracefully and need no floor.
2. **A row of buttons is a grid, not `flex-wrap`.** Wrapped, each keeps its content
   width, so lines break wherever the next label happens not to fit and the last
   button is stranded. Use
   `grid-cols-[repeat(auto-fit,minmax(10.5rem,1fr))]` with `w-full` on each
   control — `auto-fit` rather than a breakpoint, because the count usually varies
   by what the reader may do.
3. **`shrink-0` on a control group pins it at its full laid-out width.** On a
   narrow card the group runs off the edge and the last control is cut in half.
   Use `min-w-0 flex-wrap`.
4. **Decide by the card's width, not the viewport's.** Whether a heading and its
   controls fit side by side depends on viewport minus sidebar minus shell
   padding, which a `lg:` guesses at and guesses differently with the sidebar
   collapsed. Put `@container` on the wrapper and `@2xl:` on the child. A block
   that is flush-right beside something must read from the left edge once it has
   wrapped underneath it.
5. **Two plain utilities for one property are resolved by emission order**, not by
   which attribute they sit in. A static `bg-white` can beat a bound
   `:class` background. Where a state decides a property, let **one** expression
   decide it.
6. **A scroll container's background only covers the visible width.** A block
   element does not grow to its overflowing content, so a canvas behind something
   wider than the pane stops at the edge. `width: fit-content; min-width: 100%`.
7. **`[data-tour]` carries `scroll-margin-top`.** driver.js scrolls its target to
   the top of the viewport, which here is under the fixed navbar and the sticky
   sub-header, so the cut-out lands on the chrome and the step reads as broken.
   The rule is global in `app.css` — do not restate a header height.

## Charts

The palette is six validated hues as `--chart-1` … `--chart-6` in `app.css`, with
their own steps under `html.dark`. Custom properties and not utilities, because an
inline SVG's `fill` is not reached by the dark theme's `--color-*` remap.

- **Do not invent a seventh.** Six is the ceiling that stays separable under
  protanopia, deuteranopia and tritanopia on a form where each mark touches two
  others; eight fails, measurably. Fold the tail into one slot.
- **A hue follows the entity, never its rank.** Decide the slot on the server from
  what the thing *is*, so a filter or a new upload cannot repaint the survivors.
  Draw in slot order, so the ring's adjacent pairs are the validated ones.
- **Identity is never colour alone.** Every series is named on a row carrying its
  swatch, and each mark states itself on hover.
- **Text wears text tokens**, never a series colour.
- **Do not eyeball a new palette.** Run the `dataviz` skill's
  `scripts/validate_palette.js` against both surfaces — white, and the dark card's
  `#202b3b` — and fix every FAIL. The dark steps are *chosen*, not the light ones
  lightened; lightening them failed the lightness band outright.
- One drawing per fact in a card. A ring and a bar of the same split is the reader
  asking which to believe.

## Tutorials

A step is dropped silently when its `data-tour` anchor is missing, so after adding
or renaming one, diff the anchors the tours reference against the anchors the
markup defines. Note that an anchor may be **bound** (`:data-tour="'x-' + key"`),
so a grep for the literal attribute under-reports. A step whose element may not
exist needs a `fallback`, which explains and ends the tour.

Anchor a step on the `<Card>`, not on its eyebrow — `Card` has no
`inheritAttrs: false`, so the attribute falls through to its `<section>` root and
the whole card highlights.

A tour about a *page* is its own tour. `system` is about the shell and runs on
`/dashboard` only because that is where a new account lands.

## Do not add a permission check

`AdminShell`'s `MODULES` array is filtered against the shared `auth.permissions` prop, and each entry names the `permission` that reaches it (`null` when the route is deliberately public). A new entry needs its `permission:` route gate in `routes/web.php` **in the same change** — hiding a sidebar entry while leaving its route open reads as protection that is not there. Hide a button with a server-computed `can` prop on the page, never by checking `auth.permissions` in a template. See `documentation/architecture.md` → Access model.
