# The feature demo

A Playwright run that films DocTrack doing what it does, and writes out a deck
anybody can stand in front of: a clip per module, a numbered still per point
made, a narration script, and one `index.html` holding the lot.

It is **not** a test suite. `tests/` is where correctness lives, and this
asserts almost nothing on purpose — a demo that fails because a count changed
is a demo nobody runs before a meeting.

## The one decision worth knowing

**The demo is generated from `resources/js/tutorials/`, not written beside it.**

Every scene is one of the guided tours a person can start from the lightbulb in
the header. It opens the same URLs, points at the same `data-tour` elements and
reads the same words. Nothing in `documentation/e2e/` states what DocTrack does.

That is the whole point. A hand-written demo script is a second description of
this application, maintained by nobody, and it goes wrong in the way that is
hardest to notice: it keeps showing a screen that was removed, and it is read by
exactly the audience least able to tell. Here, a tour reworded is a demo
reworded, a feature that gains a tour gains a scene, and a `data-tour` anchor
somebody deletes shows up as a scene that falls back to explaining in words why
there is nothing to point at — which is the behaviour the tours already have.

Two files hold what the tours cannot:

- `tours.js` — the running order. The registry's order is the order the *menu*
  lists tours in, grouped by module; an audience needs tracked documents
  established before trails, links and trashes make sense.
- `preludes.js` — the one thing a person would have done before starting a
  tour. The register's bulk bar is drawn only while a row is ticked; the upload
  form's stamp option appears only once a file is attached; the document-page
  tour has no URL at all, because it runs on whichever document is open. Each
  prelude does that and stops. A prelude that set up a whole scene would be the
  hand-written demo this is built to avoid.

## Running it

```bash
php artisan migrate --seed     # employee 826 / password, and the lookups
npm run build                  # the demo drives the built frontend
composer run dev               # or: php artisan serve

npm run demo                   # film everything, then build the deck
```

Then open `documentation/documentation/e2e/demo/output/index.html`.

```bash
npm run demo:scene "Work with the register"   # one scene, by name
npm run demo:sheet                            # rebuild the deck from what is there
npm run demo:seed                             # file a dozen documents first
```

| Variable | Does |
| --- | --- |
| `DEMO_BASE_URL` | Where the application is. Default `http://127.0.0.1:8000`. |
| `DEMO_LOGIN` / `DEMO_PASSWORD` | Who to film as. Default `826` / `password`. |
| `DEMO_SPEED` | Multiplies every pause. `0.2` to check a change quickly, `1.4` for an audience reading along. |
| `DEMO_SLOW_MO` | Milliseconds between browser actions. |

Film as **SUPERADMIN**. A tour is offered against the signed-in account's
permissions, so a narrower account silently drops scenes rather than failing.

## What comes out

```
documentation/e2e/demo/output/
├── index.html              the deck: clips, stills and narration, one file
├── script.md               the narration as text, for whoever is presenting
├── film/01-system.webm     a clip per scene, named after it
├── stills/01-system/…      a numbered still per step, plus one clean screen
└── script/transcript.json  what was said, merged across partial runs
```

Nothing in `output/` is committed. All of it is one command away — a full run
is about 27 minutes and 250 MB, most of it video.

## Empty states are part of the demo

A scene whose element is not on screen shows the tour's own `fallback` text and
ends there — an empty trash has no row to point at. That is correct and is
shown rather than hidden: four scenes will do it on a quiet install, and the
narration says why. `npm run demo:seed` and some real use shorten that list.

## Where this can break

- **`public/hot` left behind by a stopped `npm run dev`.** Blade then asks for
  assets from a Vite server that is not running and every page is blank. Delete
  it and run `npm run build`.
- **A `data-tour` anchor removed from a page but left in a tour.** The step is
  dropped or falls back. That is the same silent break the tours already have,
  and the demo is the cheapest place to see it: run it and read the scene
  lengths in `transcript.json`.
- **Scenes build on each other's state.** The run is serial and single-worker
  deliberately; two scenes in parallel film each other's dialogs.
