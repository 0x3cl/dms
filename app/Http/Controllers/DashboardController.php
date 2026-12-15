<?php

namespace App\Http\Controllers;

use App\Enums\AccessRequestStatus;
use App\Enums\DocumentAction;
use App\Enums\DocumentVisibility;
use App\Enums\FileCategory;
use App\Models\AccessRequest;
use App\Models\Document;
use App\Models\DocumentDownload;
use App\Models\DocumentLog;
use App\Models\File;
use App\Models\Folder;
use App\Models\ShareLink;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    /**
     * How many days the activity chart covers. Two weeks is the window where a
     * daily bar is still legible at this width and still says something about
     * a working rhythm — a month of bars in the same card is a texture rather
     * than a reading.
     */
    private const ACTIVITY_DAYS = 14;

    /**
     * Which of the six chart hues each kind wears, and it is a property of
     * the kind rather than of its size.
     *
     * Colour follows the entity, never its rank: if the hue came from the
     * slice's position in a list sorted by bytes, uploading one large video
     * would repaint every other wedge, and somebody who had learnt that blue
     * is their documents would be reading a different chart from one week to
     * the next.
     *
     * Six and not eight, because six is the most hues that stay separable
     * from one another for a colour-blind reader on a ring where each wedge
     * touches two others — eight fails that test, measurably. So the three
     * that an office of documents has least of share the last slot, and the
     * list beside the chart still states all eight separately, which is
     * where the detail belongs.
     */
    private const CHART_SLOTS = [
        'document' => 1,
        'spreadsheet' => 2,
        'presentation' => 3,
        'image' => 4,
        'video' => 5,
        'audio' => 6,
        'archive' => 6,
        'other' => 6,
    ];

    public function index(Request $request): Response
    {
        $user = $request->user();

        // Which documents this person has taken delivery of. One query, used
        // for both the count and the list below it; the actions that count as
        // delivery live on DocumentAction rather than in a literal array here.
        //
        // There is no "ended" figure any more: the End Action is gone, so a
        // document has no lifecycle state to count.
        $deliveredIds = $user->deliveredDocumentIds();

        /*
         * Every figure about "my documents" narrows by the same subquery
         * rather than by `whereHas`, which would run a correlated existence
         * check per row on four separate counts. `uploadedBy` is the one
         * statement of what "mine" means on the register, so nothing here
         * restates it.
         */
        $mine = fn () => Document::query()->uploadedBy($user->id)->select('documents.id');

        return Inertia::render('dashboard/index', [
            /*
             * Which of this page's own doors this account may actually walk
             * through.
             *
             * Resolved here rather than from `auth.permissions` in the
             * template, for the reason every other screen here resolves it
             * here: that array is for drawing navigation and nothing on it is
             * ever an authorization decision. What it buys is narrower than it
             * looks — nothing on this page is anybody else's data, so none of
             * these gates protects a figure. They stop the page offering a
             * tile or a button that answers 403, which is the same rule the
             * sidebar keeps: a visible control over a closed route reads as
             * protection that is not there, in reverse.
             *
             * `/documents/track` needs none: it is inside the auth group with
             * no permission of its own, because looking a code up is something
             * every account may do.
             */
            'can' => [
                'readDocuments' => $user->can('documents.read'),
                'fileDocument' => $user->can('documents.create'),
                'readFiles' => $user->can('files.read'),
            ],
            'stats' => [
                'uploaded' => Document::query()->uploadedBy($user->id)->count(),
                'received' => $deliveredIds->count(),
                // Tagged *on* a document, which is not the same question as
                // having acknowledged one: `receivedDocuments()` carries
                // `wherePivotNull('revoked_at')`, so a removed viewer stops
                // being counted without this restating that rule.
                'tagged' => $user->receivedDocuments()->count(),
                'storage_bytes' => (int) File::query()->where('user_id', $user->id)->sum('size_bytes'),
                'files' => File::query()->where('user_id', $user->id)->count(),
                /*
                 * Answerable by this person, which is the document's *live*
                 * owner and not the `owner_id` snapshot the request was
                 * written with — a transferred document's pending requests
                 * become answerable by whoever holds it now, and the tile has
                 * to agree with the endpoint that decides them.
                 */
                'pending_requests' => AccessRequest::query()
                    ->where('status', AccessRequestStatus::Pending)
                    ->whereIn('document_id', $mine())
                    ->count(),
                // Links of this person's own minting that a holder could still
                // redeem today. `usable()` is the same clause redemption
                // asks, so the count cannot promise a link that has expired
                // or spent its last view.
                'links' => ShareLink::query()->usable()->where('created_by_id', $user->id)->count(),
                'trashed' => File::onlyTrashed()->where('user_id', $user->id)->count()
                    + Folder::onlyTrashed()->where('user_id', $user->id)->where('is_root', false)->count()
                    + Document::query()->withdrawnBy($user->id)->count(),
                /*
                 * What the trash is still occupying on disk, which is the
                 * other half of the figure above it.
                 *
                 * `storage_bytes` reads through the soft-delete scope, so it
                 * is what this person has *live* — and a trashed file is still
                 * on disk until `files:purge` unlinks it. Two figures sitting
                 * in one strip, one of them silently excluding what the other
                 * counts, is how somebody reads "120 MB used" beside a trash
                 * holding 400 MB and concludes the first is the whole answer.
                 * So the storage tile states what its own figure leaves out.
                 */
                'trashed_bytes' => (int) File::onlyTrashed()->where('user_id', $user->id)->sum('size_bytes'),
                // Copies of this person's documents that have left the server.
                // The register of releases, not the trail, because that is the
                // table whose every row is one copy.
                'downloads' => DocumentDownload::query()->whereIn('document_id', $mine())->count(),
            ],
            /*
             * The classification split, which the four old tiles could not
             * state: they counted public and private and left confidential
             * uncounted anywhere on the screen. Read from the enum rather
             * than from three literals, so a level added later appears here
             * without this method being edited.
             */
            'classification' => $this->classification($user->id),
            'activity' => $this->activity($user),
            /*
             * What this person files most. `documents.type` is the snapshot of
             * the type's name at filing, so this keeps reading after a type is
             * renamed or retired — which is the whole reason that column is a
             * snapshot rather than a join.
             */
            /*
             * Storage by kind, folded from one query rather than asked once
             * per category. `FileCategory` is extension-first and is the one
             * place "what counts as a spreadsheet" is stated, so the chart
             * and the file manager's own filter cannot disagree about it.
             */
            'kinds' => $this->kinds($user->id),
            /*
             * Who is actually reading this person's filing. A trail row
             * carries its actor's name and face as snapshots, so this needs
             * no join and still renders after an account is closed — and the
             * figure is the point: "filed 40 documents" says nothing about
             * whether anybody opened them.
             */
            'readers' => $this->readers($user),
            /*
             * Which of this person's documents are actually being opened.
             * The companion to `readers` and the other half of the same
             * complaint: that a register tells you what you filed and
             * nothing about whether any of it was read.
             */
            'busiest' => $this->busiest($user->id),
            /*
             * How the asking has gone on this person's documents. Pending is
             * already a tile, because it is the one that is work; granted and
             * denied are here because a count of what is waiting says nothing
             * about whether anybody has been answering.
             */
            'requests' => $this->requests($mine()),
            // Documents tagged to this person that they have not yet
            // acknowledged. The complement of `$deliveredIds` over the live
            // recipient list, which is the one list that already drops a
            // revoked viewer.
            'awaiting' => $user->receivedDocuments()
                ->whereNotIn('documents.id', $deliveredIds)
                ->with(['user:id,name', 'file:id,version,extension,mime_type'])
                ->latest('documents.created_at')
                ->limit(5)
                // Every column qualified: this reads through the
                // `document_recipients` pivot, so a bare `user_id` is
                // ambiguous against the join.
                ->get([
                    'documents.id', 'documents.title', 'documents.code', 'documents.type',
                    'documents.visibility', 'documents.user_id', 'documents.file_id',
                    'documents.uploader_name', 'documents.created_at',
                ]),
            /*
             * The office's own totals, for a reader whose role already opens
             * the All tab. Gated on the grant rather than on a role name, and
             * resolved in the controller rather than in the page: a figure a
             * template decides to hide is a disclosure the server still made.
             */
            'office' => $user->can('documents-all.read') ? $this->office() : null,
            'types' => Document::query()
                ->uploadedBy($user->id)
                ->selectRaw('type, COUNT(*) as total')
                ->groupBy('type')
                ->orderByDesc('total')
                ->limit(5)
                ->get()
                ->map(fn ($row) => [
                    'type' => $row->type === null || $row->type === '' ? 'Unspecified' : $row->type,
                    'total' => (int) $row->total,
                ])
                ->all(),
            // Only a handful each: the full lists live behind their own
            // paginated screens rather than being loaded in full here, which
            // is what the old dashboard did with every document in the system.
            //
            // `file` carries the four columns FileTypeBadge reads and nothing
            // else: the kind comes from the extension with the sniffed type as
            // the fallback, and the version is what the badge says it is
            // describing. A row whose document has no file simply draws none.
            'recentUploads' => Document::query()
                ->uploadedBy($user->id)
                ->with('file:id,version,extension,mime_type')
                ->latest()
                ->limit(5)
                ->get(['id', 'title', 'code', 'type', 'visibility', 'file_id', 'created_at']),
            'recentReceived' => Document::query()
                ->whereKey($deliveredIds)
                ->with(['user:id,name', 'file:id,version,extension,mime_type'])
                ->latest()
                ->limit(5)
                ->get(['id', 'title', 'code', 'type', 'visibility', 'user_id', 'file_id', 'uploader_name', 'created_at']),
            // The trail carries the actor's own snapshot, so this needs only
            // the document it points at.
            'recentActivity' => $user->documentLogs()
                ->with('document:id,title,code')
                ->latest('occurred_at')
                ->limit(6)
                ->get(['id', 'document_id', 'action', 'remarks', 'occurred_at']),
        ]);
    }

    /**
     * This person's storage, folded into the coarse kinds the file manager
     * filters by.
     *
     * One query over the extensions actually present, then folded in PHP —
     * not one query per category, which would be eight round trips to answer
     * a question the first one already carries. A kind with nothing in it is
     * dropped here, unlike the classification bars: there the empty row is
     * the information, because the reader is being told what the levels
     * *are*; here it is eight lines of nought in a card about what somebody
     * has.
     *
     * @return list<array{kind: string, label: string, icon: string, files: int, bytes: int}>
     */
    private function kinds(int $userId): array
    {
        $rows = File::query()
            ->where('user_id', $userId)
            ->selectRaw('extension, COUNT(*) as files, SUM(size_bytes) as bytes')
            ->groupBy('extension')
            ->get();

        // Built once, so the fold below is a lookup rather than a scan of
        // every category's list per row.
        $index = [];

        foreach (FileCategory::cases() as $category) {
            foreach ($category->extensions() as $extension) {
                $index[$extension] = $category;
            }
        }

        $totals = [];

        foreach ($rows as $row) {
            // Anything no category claims is Other, which is how that case is
            // defined — the complement, never a list of its own.
            $category = $index[strtolower((string) $row->extension)] ?? FileCategory::Other;

            $totals[$category->value]['files'] = ($totals[$category->value]['files'] ?? 0) + (int) $row->files;
            $totals[$category->value]['bytes'] = ($totals[$category->value]['bytes'] ?? 0) + (int) $row->bytes;
        }

        $kinds = [];

        foreach (FileCategory::cases() as $category) {
            if (! isset($totals[$category->value])) {
                continue;
            }

            $kinds[] = [
                'kind' => $category->value,
                'label' => $category->label(),
                'icon' => $category->icon(),
                'slot' => self::CHART_SLOTS[$category->value],
                'files' => $totals[$category->value]['files'],
                'bytes' => $totals[$category->value]['bytes'],
            ];
        }

        usort($kinds, fn (array $a, array $b) => $b['bytes'] <=> $a['bytes']);

        return $kinds;
    }

    /**
     * Who has been opening this person's documents.
     *
     * Grouped on the snapshot columns rather than on `actor_id`, for the
     * reason every page that reads these tables does: the snapshot says what
     * was true when it happened and survives the account. Grouping on the id
     * would blank the name of anybody since closed, and leave a row keyed on
     * a number.
     *
     * The reader themselves is excluded. Opening your own document is not
     * readership, and left in it is almost always the top row — which would
     * make the card a mirror rather than an answer.
     *
     * @return list<array{name: string, avatar_seed: ?string, profile_image: ?string, opens: int}>
     */
    private function readers(User $user): array
    {
        return DocumentLog::query()
            ->whereIn('document_id', Document::query()->uploadedBy($user->id)->select('documents.id'))
            ->whereIn('action', [DocumentAction::Viewed->value, DocumentAction::Downloaded->value])
            ->where(fn ($query) => $query->whereNull('actor_id')->orWhere('actor_id', '!=', $user->id))
            ->selectRaw('actor_name, actor_avatar_seed, actor_profile_image, COUNT(*) as opens')
            ->groupBy('actor_name', 'actor_avatar_seed', 'actor_profile_image')
            ->orderByDesc('opens')
            ->limit(5)
            ->get()
            ->map(fn ($row) => [
                'name' => $row->actor_name,
                'avatar_seed' => $row->actor_avatar_seed,
                'profile_image' => $row->actor_profile_image,
                'opens' => (int) $row->opens,
            ])
            ->all();
    }

    /**
     * The institute's own totals, for a reader who already holds the grant
     * that opens the register's All tab.
     *
     * Counts and nothing else: no titles, no names, no codes. "How much is
     * there" is what the All grant already implies, where a list here would
     * be a second, unpaginated version of a screen that exists.
     *
     * @return array{documents: int, documents_this_month: int, people: int, files: int, storage_bytes: int}
     */
    private function office(): array
    {
        return [
            'documents' => Document::query()->count(),
            'documents_this_month' => Document::query()
                ->where('created_at', '>=', Carbon::now()->startOfMonth())
                ->count(),
            'people' => User::query()->count(),
            'files' => File::query()->count(),
            'storage_bytes' => (int) File::query()->sum('size_bytes'),
        ];
    }

    /**
     * This person's most-opened documents.
     *
     * Counted off the trail rather than off a column, because there is no
     * column: a view is an event and the register keeps events. Grouped on
     * `document_id` and then hydrated in one query, so this is two round
     * trips rather than a `withCount` that would have to scan every document
     * the person has ever filed to rank five of them.
     *
     * @return list<array{code: string, title: string, opens: int}>
     */
    private function busiest(int $userId): array
    {
        $opens = DocumentLog::query()
            ->whereIn('document_id', Document::query()->uploadedBy($userId)->select('documents.id'))
            ->whereIn('action', [DocumentAction::Viewed->value, DocumentAction::Downloaded->value])
            ->selectRaw('document_id, COUNT(*) as opens')
            ->groupBy('document_id')
            ->orderByDesc('opens')
            ->limit(5)
            ->pluck('opens', 'document_id');

        if ($opens->isEmpty()) {
            return [];
        }

        $documents = Document::query()
            ->whereKey($opens->keys())
            ->get(['id', 'title', 'code'])
            ->keyBy('id');

        $rows = [];

        foreach ($opens as $id => $count) {
            // A document withdrawn since keeps its trail rows, so the count
            // can outlive the row it is about; it is simply not listed.
            if (! $documents->has($id)) {
                continue;
            }

            $rows[] = [
                'code' => $documents[$id]->code,
                'title' => $documents[$id]->title,
                'opens' => (int) $count,
            ];
        }

        return $rows;
    }

    /**
     * How the asking has gone on this person's documents.
     *
     * One grouped query over all three states rather than three counts, and
     * the states come from the enum so a fourth could not be added without
     * appearing here.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Document>  $mine
     * @return array<string, int>
     */
    private function requests($mine): array
    {
        $counts = AccessRequest::query()
            ->whereIn('document_id', $mine)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $summary = [];

        foreach (AccessRequestStatus::cases() as $status) {
            $summary[$status->value] = (int) ($counts[$status->value] ?? 0);
        }

        return $summary;
    }

    /**
     * One row per visibility level, every level present whether or not this
     * person has filed anything at it.
     *
     * A level with nothing behind it is reported as zero rather than omitted,
     * because a breakdown that silently drops its empty rows reads as a
     * complete picture of a narrower set — the reader cannot tell "no
     * confidential documents" from "confidential is not counted here", which
     * is the mistake the four old tiles made.
     *
     * @return list<array{level: string, label: string, total: int}>
     */
    private function classification(int $userId): array
    {
        $counts = Document::query()
            ->uploadedBy($userId)
            ->selectRaw('visibility, COUNT(*) as total')
            ->groupBy('visibility')
            ->pluck('total', 'visibility');

        return array_map(fn (DocumentVisibility $level) => [
            'level' => $level->value,
            'label' => $level->label(),
            'total' => (int) ($counts[$level->value] ?? 0),
        ], DocumentVisibility::cases());
    }

    /**
     * This person's own trail rows per day, newest day last.
     *
     * Grouped in SQL and then filled in PHP, because a day on which nothing
     * happened has no row to group — and a chart that omits it draws a
     * fortnight of activity as a continuous run, which is the one thing a
     * daily chart must not do. The gap is the information.
     *
     * @return array{days: list<array{date: string, label: string, total: int}>, total: int, peak: int}
     */
    private function activity($user): array
    {
        $start = Carbon::today()->subDays(self::ACTIVITY_DAYS - 1);

        $counts = $user->documentLogs()
            ->where('occurred_at', '>=', $start)
            ->selectRaw('DATE(occurred_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->pluck('total', 'day');

        $days = [];

        for ($offset = 0; $offset < self::ACTIVITY_DAYS; $offset++) {
            $date = $start->copy()->addDays($offset);
            $key = $date->toDateString();

            $days[] = [
                'date' => $key,
                'label' => $date->format('D j M'),
                'total' => (int) ($counts[$key] ?? 0),
            ];
        }

        return [
            'days' => $days,
            'total' => array_sum(array_column($days, 'total')),
            'peak' => max(1, ...array_column($days, 'total')),
        ];
    }
}
