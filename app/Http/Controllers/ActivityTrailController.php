<?php

namespace App\Http\Controllers;

use App\Enums\ActivityAction;
use App\Models\ActivityLog;
use App\Support\CsvStream;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Everything that has happened to a file or folder.
 *
 * Its own permission (`activity-trails.read`), because it reaches across every
 * account's storage — unlike a document's own trail, which is scoped to a
 * document the viewer can already read.
 *
 * The rows carry their own snapshot of the actor and the subject, so this needs
 * **no eager loading at all** and the search reads one table. The alternative —
 * joining live records — is what made the old trail rewrite itself whenever the
 * org chart changed.
 */
class ActivityTrailController extends Controller
{
    public function index(Request $request): Response
    {
        $entries = $this->entries($request);
        $search = $request->string('search')->toString();
        $action = $request->string('action')->toString() ?: null;
        $from = $request->date('from');
        $to = $request->date('to');

        return Inertia::render('activity-trails/index', [
            'entries' => $this->query($request)
                ->latest('occurred_at')
                ->latest('id')
                ->paginate($entries)
                ->withQueryString(),
            'actions' => ActivityAction::options(),
            'filters' => [
                'entries' => $entries,
                'search' => $search,
                'action' => $action,
                'from' => $from?->toDateString(),
                'to' => $to?->toDateString(),
            ],
        ]);
    }

    /**
     * The filtered rows, as one builder.
     *
     * The page and the export ask this and nothing else, because an export
     * that re-derived its own `where` clauses is a second answer to what the
     * reader asked for — and the first thing it gets wrong is a filter nobody
     * notices is missing from the file.
     *
     * @return Builder<ActivityLog>
     */
    private function query(Request $request): Builder
    {
        $from = $request->date('from');
        $to = $request->date('to');

        return ActivityLog::query()
            ->matching($request->string('search')->toString())
            ->ofAction($request->string('action')->toString() ?: null)
            ->when($from, fn ($query) => $query->where('occurred_at', '>=', $from->startOfDay()))
            ->when($to, fn ($query) => $query->where('occurred_at', '<=', $to->endOfDay()));
    }

    /**
     * The same rows, as a file.
     *
     * Everything on the row is a **snapshot** — the actor's name, their
     * office, the subject's name — which is what makes this export worth
     * anything a year later: it says what was true when it happened, and a
     * division renamed since cannot rewrite it. Ids go in the file beside the
     * names rather than instead of them, because an auditor following a row
     * back needs the handle and a reader needs the words.
     *
     * No `ip_address` column here and no token anywhere: the first belongs to
     * the download register, which is the report that exists to answer where
     * a *copy* went, and the second would make an export a way to obtain the
     * credential it was written to monitor.
     */
    public function export(Request $request): StreamedResponse
    {
        $query = $this->query($request);

        return CsvStream::download(
            'activity-trail-'.now()->format('Y-m-d').'.csv',
            ['When', 'Action', 'Actor', 'Actor ID', 'Division', 'Section', 'Subject', 'Subject type', 'Subject version', 'Outcome', 'Details'],
            function (callable $write) use ($query): void {
                $query->orderBy('id')->lazyById(500)->each(function (ActivityLog $row) use ($write): void {
                    $write([
                        $row->occurred_at,
                        $row->action?->label() ?? $row->getRawOriginal('action'),
                        $row->actor_name,
                        $row->actor_id,
                        $row->division_name,
                        $row->section_name,
                        $row->subject_label,
                        $row->subject_type,
                        $row->subject_version,
                        $row->context['outcome'] ?? null,
                        $row->context['error'] ?? null,
                    ]);
                });
            },
        );
    }

    private function entries(Request $request): int
    {
        $entries = $request->integer('entries', 25);

        return in_array($entries, [10, 25, 50], true) ? $entries : 25;
    }
}
