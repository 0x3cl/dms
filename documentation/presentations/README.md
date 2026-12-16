# Presentations

Exported decks, kept here so the repository carries the version that was actually
shown rather than a link to something that may since have been edited.

| File | What it is | Source |
| --- | --- | --- |
| `doctrack-features.pdf` | 19 slides, feature by feature: what each one is, in a sentence or two, with a screenshot beside it and a use case saying when somebody reaches for it. Written for an office audience. | `doctrack-features.html` in this folder, printed with headless Chrome |
| `doctrack-overview.pdf` | 23 slides, module by module, with screenshots: what DocTrack is, the four steps a document goes through, then Dashboard, Track Document, Documents, Inside a Document, in-browser viewing and editing, and the rest of the modules. Written for an office audience, not for developers. | Canva, *DocTrack Overview* (`DAHdtKyvxGY`), exported at pro quality on 2026-12-15 |
| `screenshots/` | The 16 captures the features deck draws on, 1440×900, taken from a running install on 2026-12-16. | Captured from a local install |

The prose version of the same material is `documentation/features.md`, which is the
one to edit first — the deck follows it.

## Re-exporting the features deck

The slides are in `doctrack-features.html`, so the deck is edited as text and
printed rather than redrawn:

```bash
google-chrome --headless=new --disable-gpu --no-pdf-header-footer \
  --print-to-pdf-no-header \
  --print-to-pdf=documentation/presentations/doctrack-features.pdf \
  "file://$PWD/documentation/presentations/doctrack-features.html"
```

The page box is `1280pt × 720pt` with no margin, which is why each `<section>`
prints as one 16:9 slide. Replacing a screenshot is replacing a file in
`screenshots/` under the same name; nothing else has to change.

**Do not edit the PDF.** It is a build output, and an edit to it is a slide the
HTML no longer says.

## Keeping it honest

**A deck is a snapshot and this folder does not make it a living document.** The
screenshots are of a running install on the day they were taken, so a screen
redesigned afterwards leaves the slide behind — which is fine for a record of what
was presented and misleading if anybody reads it as current.

Known drift as of 2026-12-15: the **Dashboard** slide of `doctrack-overview.pdf`
shows the four-figure strip and two lists the page had before it grew the
classification, activity, storage, readership, waiting and request cards. Re-export
from the Canva design rather than editing the PDF, and replace the file in place so
the path stays stable. `doctrack-features.pdf` shows that page as it is now.
