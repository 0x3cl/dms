# DocTrack

A document management system for **DOST-PTRI**. Staff upload an office document; DocTrack stamps it with a tracking code and a printable QR label, and every view, download, acknowledgement and hand-off from then on is written to an audit trail anyone holding the document can follow.

A document carries one of three levels. **Public** is readable by anyone holding its tracking code, with no account. **Private** and **confidential** are readable by the uploader and the people tagged on the document, identically — what separates them is the link: a private document can be given a URL that opens without an account, and a confidential one never can. Tagged recipients are notified in the app.

## Stack

Laravel 12 · Inertia 2 · Vue 3 · Tailwind 4 · MySQL 8 · Pest

The frontend is Vue 3 written as **plain `.js` components** with inline templates — there are no `.vue` files. See [`documentation/project-stack.md`](documentation/project-stack.md) for the full table and [`documentation/design-system.md`](documentation/design-system.md) for the visual contract.

## Local setup

```bash
composer install
npm install

cp .env.example .env
php artisan key:generate
# set DB_DATABASE / DB_USERNAME / DB_PASSWORD in .env

php artisan migrate
php artisan db:seed

# Required: uploaded documents and QR labels 404 without it.
php artisan storage:link
```

Then run the app:

```bash
composer run dev     # serve + queue + vite together
# or separately:
php artisan serve
npm run dev
```

The seeded administrator is employee ID **`826`**, password **`password`**. `db:seed` also creates ten sample staff accounts (`1001`–`1010`) with the same password — so it must not be run against a deployment carrying real people. Sign in with either the employee ID or the email address, in the one field.

`db:seed` is **required**, not optional: a tracking code takes its prefix from `document_types` and every route is gated on a permission held by a role, so neither exists until it has run.

## Tests

Tests run against their own MySQL database, not in-memory SQLite — the deployment target ships `pdo_mysql` but not `pdo_sqlite`. Create it once:

```sql
CREATE DATABASE dms_test;
```

```bash
php artisan test --compact                      # everything
php artisan test --compact --filter=testName    # one test
vendor/bin/pint                                 # format PHP
npm run build                                   # a Vue inline template only fails at build time
```

CI (`.github/workflows/tests.yml`) runs Pint, the frontend build and the test suite against a MySQL service container on every push and pull request to `main` and `develop`.

## Commands

Six of the commands are this application's own. Each exists because what it does cannot be a screen: it runs from a shell on a deployment, over the whole store, with no session and no request.

### Fill an empty register

Development only. An empty register is the hardest version of this app to work on — every tab, filter, trail and preview pane renders its empty state, so none of them can be judged. These file real bytes through the real registrar, so the rows are shaped like real ones.

```bash
php artisan create-document --employee=826
php artisan create-document --amount=25 --employee=826 --type=excel
php artisan create-document --amount=10 --employee=random --type=random
php artisan create-document --amount=5  --employee=826 --type=docx --stamp
```

| Flag | |
| --- | --- |
| `--amount=N` | How many to file. Default 1. |
| `--employee=ID` | Whose filing history these become. `random` picks one live account for the whole run. **Required** — who filed a document is printed beside its tracking code and copied onto every audit row, so it is never guessed. |
| `--type=KIND` | `excel`, `pdf`, `img`, `docx`, `random`. Default `random`. |
| `--stamp` | Draw the tracking code into the bytes, where the format allows. A PDF is stamped in the browser, so `--type=pdf --stamp` files good documents that carry no mark and says how many. |
| `--force` | Skip the confirmation outside local. |

### Reconcile the store

Two directions: rows nothing points at, and bytes nothing points at.

```bash
php artisan files:purge --dry-run
php artisan files:purge --days=30 --orphans --disk
```

| Flag | |
| --- | --- |
| `--days=N` | Only items trashed at least this long ago. Default 30. |
| `--orphans` | Also remove file rows no document and no folder points at. |
| `--disk` | Also remove bytes on disk no row points at. Refuses to delete anything when the reference set comes back empty — an empty set is far more often an unmigrated database than an empty store. |
| `--dry-run` | Report without removing. |

### Move an existing store into the dated layout

Every path is `files/{YYYY}/{MM}/…`. This migrates a store written under the old scheme: it copies, verifies, repoints the column and only then unlinks, so an interruption leaves a duplicate byte rather than a row pointing at nothing.

```bash
php artisan files:reorganize                      # dry run
php artisan files:reorganize --apply --prune-empty
```

### One-offs

Each is the other half of a decision already made, and each reports before it writes.

```bash
php artisan files:import-documents --dry-run         # off the public disk, once per install
php artisan files:flatten-tracked-folders --dry-run  # out of the old `Tracked Documents {year}` folders
php artisan brand:icons                              # favicon.ico + icon-*.png from public/ptri.png
php artisan brand:icons --source=other.png           # …from a different logo
```

Three of these take `--dry-run` and `files:reorganize` inverts it to `--apply`, which is one rule read from either end: a command that moves or unlinks other people's bytes states what it would do before it does it, and the safe answer is the default. `brand:icons` needs none because it only rewrites generated art, and `create-document` only adds rows — it asks before running outside local instead.

## A note on access

Access is **role-based**. A user holds one role, a role holds `{module}.{action}` permissions, and every module route is gated on one. The whole vocabulary lives in `App\Support\Modules`, which the roles screen, the seeder, the route middleware and the sidebar are all built from — so a permission that gates nothing cannot be handed out.

**There is no self-registration.** An account is made on the Users screen by somebody who can already reach it, because that is the only place its role can be chosen.

Beside that sits a second, per-record model that the roles do not override: `App\Services\Access\AccessResolver` decides every read of a document, file or folder, first-match-wins and failing closed. A module permission says the capability exists for this user; the resolver still decides which document. Both are covered by differential tests — `FileListingTest` holds the SQL listing to what the resolver grants, and `ChannelAuthorizationTest` holds the websocket channels to the same.

## Documentation

| File | Owns |
| --- | --- |
| [`AGENTS.md`](AGENTS.md) | The fast path for anyone (or anything) changing this code: source map, working rules, invariants |
| [`CLAUDE.md`](CLAUDE.md) | Architectural "why" for cross-module work |
| [`documentation/project-stack.md`](documentation/project-stack.md) | Stack and directory map |
| [`documentation/design-system.md`](documentation/design-system.md) | Tokens, component inventory, page recipes |
| [`documentation/architecture.md`](documentation/architecture.md) | Request lifecycle, shared props, data model, routes |
| [`documentation/migration-notes.md`](documentation/migration-notes.md) | The Blade-to-Inertia conversion record |
| [`documentation/modules/`](documentation/modules/README.md) | One doc per module |
