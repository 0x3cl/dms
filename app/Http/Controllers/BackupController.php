<?php

namespace App\Http\Controllers;

use App\Enums\ActivityAction;
use App\Jobs\CopyBackupToGoogleDrive;
use App\Jobs\CreateBackup;
use App\Models\ActivityLog;
use App\Models\BackupRun;
use App\Models\BackupSetting;
use App\Services\Backups\BackupArchive;
use App\Services\Backups\BackupPrerequisites;
use App\Services\Backups\GoogleDriveBackupMirror;
use App\Services\Backups\GoogleDriveFilesystemFactory;
use App\Services\Files\DeletionConfirmation;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The Backups screen: the schedule, the archives, and what happens to them.
 *
 * Five grants reach it and each one names a different act — see
 * `App\Support\Modules` for why `download` is not part of `read` and `create`
 * is not part of `write`.
 *
 * ## index() must render on an install where nothing works
 *
 * No `mysqldump`, no queue worker, no cron, no Google account, no archive ever
 * taken, and a role holding **only** `backups.read` — which is exactly the state
 * `RolePermissionAcceptanceTest` sweeps every module's screen in. So every
 * lookup here tolerates absence rather than assuming configuration, and what is
 * missing is reported on the page instead of throwing.
 */
class BackupController extends Controller
{
    public function __construct(private readonly DeletionConfirmation $confirmation) {}

    /**
     * Archives are browsed as folders: the top level lists one card per date,
     * and `?folder=` opens a single date's files.
     *
     * The listing comes from the **disk**, not from `backup_runs`, which is what
     * makes an archive restored from somewhere else still appear and a deleted
     * one still have a history. Runs are joined back by basename, and only for
     * the dates on screen.
     */
    public function index(Request $request, BackupArchive $archive, BackupPrerequisites $prerequisites): Response
    {
        $entries = $request->integer('entries', 10);
        $entries = in_array($entries, [10, 25, 50], true) ? $entries : 10;

        $search = trim($request->string('search')->value());

        $type = $request->string('type')->value();
        $type = in_array($type, BackupArchive::TYPES, true) ? $type : '';

        $target = $request->string('target')->value();
        $target = in_array($target, BackupArchive::TARGETS, true) ? $target : '';

        $date = $request->string('date')->value();
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : '';

        $folder = $request->string('folder')->value();
        $folder = preg_match('/^\d{4}-\d{2}-\d{2}$/', $folder) === 1 ? $folder : '';

        $files = collect($archive->list())
            ->when($search !== '', fn (Collection $all): Collection => $all->filter(
                fn (array $backup): bool => str_contains($backup['filename'], $search),
            ))
            ->when($type !== '', fn (Collection $all): Collection => $all->where('type', $type))
            ->when($target !== '', fn (Collection $all): Collection => $all->where('target', $target))
            ->when($date !== '', fn (Collection $all): Collection => $all->where('date', $date));

        $items = $folder !== ''
            ? $files->where('date', $folder)->values()
            : $files->groupBy('date')
                ->map(fn (Collection $folderFiles, string $folderDate): array => [
                    'date' => $folderDate,
                    'count' => $folderFiles->count(),
                    'manual_count' => $folderFiles->where('type', 'manual')->count(),
                    'auto_count' => $folderFiles->where('type', 'auto')->count(),
                    'database_count' => $folderFiles->where('target', 'database')->count(),
                    'files_count' => $folderFiles->where('target', 'files')->count(),
                    'size' => $folderFiles->sum('size'),
                    'latest_at' => $folderFiles->max('created_at'),
                ])
                ->sortKeysDesc()
                ->values();

        $page = Paginator::resolveCurrentPage();
        $dates = $folder !== ''
            ? [$folder]
            : $items->pluck('date')->filter()->unique()->values()->all();

        $driveConfigured = app(GoogleDriveFilesystemFactory::class)->isConfigured();
        $user = $request->user();
        $setting = BackupSetting::current();

        return Inertia::render('backups/index', [
            /*
             * The state of the thing, before any of the controls for changing
             * it. A backups page is read far more often than it is used, and
             * what it is read for is one question — "is this office actually
             * backed up?" — which the archive listing answers only by being
             * counted by eye, and which the schedule panel does not answer at
             * all: a schedule says what is *meant* to happen.
             *
             * Computed over the whole store rather than the page, since a
             * summary of the ten rows that happen to be on screen is the one
             * number nobody wants.
             */
            'summary' => $this->summary($archive, $setting),
            'setting' => $this->settingPayload($setting),
            'frequencies' => BackupSetting::FREQUENCIES,
            'maxTimes' => BackupSetting::MAX_TIMES,
            'targets' => BackupArchive::TARGETS,
            'filters' => compact('entries', 'search', 'type', 'target', 'date', 'folder'),
            'items' => new LengthAwarePaginator(
                $items->forPage($page, $entries)->values(),
                $items->count(),
                $entries,
                $page,
                ['path' => Paginator::resolveCurrentPath(), 'query' => $request->query()],
            ),
            'runs' => BackupRun::query()
                ->whereIn('status', BackupRun::ACTIVE_STATUSES)
                ->latest('id')
                ->get()
                ->map
                ->toBroadcastArray(),
            'prerequisites' => $prerequisites->all(),
            /*
             * Server-computed, because the design system's rule is that a
             * button's visibility comes from a `can` prop and never from the
             * shared `auth.permissions` array — that array is for navigation,
             * and nothing is ever decided by it.
             */
            'can' => [
                'write' => $user?->can('backups.write') ?? false,
                'create' => $user?->can('backups.create') ?? false,
                'download' => $user?->can('backups.download') ?? false,
                'delete' => $user?->can('backups.delete') ?? false,
                'cloud' => $user?->can('cloud-backup.read') ?? false,
            ],
            'driveConfigured' => $driveConfigured,
            'driveStates' => $this->driveStates($dates),
            'driveFolders' => $this->driveFolderStates($files, $dates),
            /*
             * Deferred, because it is a Drive round trip **per archive**: the
             * page renders from the recorded state first, and only an opened
             * folder is checked, so the cost is bounded to what is on screen.
             */
            'driveChecked' => $folder !== '' && $driveConfigured
                ? Inertia::defer(fn (): array => $this->verifyAgainstDrive($folder, $archive))
                : null,
        ]);
    }

    /** The schedule, shaped for the page. The model is never passed raw. */
    private function settingPayload(BackupSetting $setting): array
    {
        return [
            'is_enabled' => (bool) $setting->is_enabled,
            'frequency' => $setting->frequency ?? 'daily',
            'targets' => $setting->targets ?? ['database', 'files'],
            'weekdays' => $setting->weekdays ?? [],
            'month_days' => $setting->month_days ?? [],
            'times' => $setting->times ?: ['02:00'],
            'keep_for_days' => (int) ($setting->keep_for_days ?? 0),
            'last_run_at' => $setting->last_run_at?->toDateTimeString(),
            'updated_by' => $setting->updated_by_name,
        ];
    }

    /**
     * Save the schedule and the retention window.
     *
     * No `{setting}` in the URL: there is one schedule, so there is nothing for
     * a route parameter to name — the `upload-settings` precedent.
     */
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'is_enabled' => ['required', 'boolean'],
            'frequency' => ['required', Rule::in(BackupSetting::FREQUENCIES)],
            /*
             * An enabled schedule with nothing to archive would come due every
             * night and produce no backup at all — a module reporting itself as
             * working while doing nothing, which is the failure this whole
             * feature exists to prevent.
             */
            'targets' => [Rule::requiredIf($request->boolean('is_enabled')), 'array', 'min:1'],
            'targets.*' => [Rule::in(BackupArchive::TARGETS), 'distinct'],
            'weekdays' => [Rule::requiredIf($request->input('frequency') === 'weekly'), 'array'],
            'weekdays.*' => ['integer', 'between:0,6', 'distinct'],
            'month_days' => [Rule::requiredIf($request->input('frequency') === 'monthly'), 'array'],
            'month_days.*' => ['integer', 'between:1,31', 'distinct'],
            'times' => ['required', 'array', 'min:1', 'max:'.BackupSetting::MAX_TIMES],
            'times.*' => ['date_format:H:i', 'distinct'],
            // 0 is retention off, and is deliberately a permitted value rather
            // than a missing one. Two years is the ceiling.
            'keep_for_days' => ['required', 'integer', 'between:0,730'],
        ], [
            'targets.required' => 'Choose at least one thing to back up.',
            'weekdays.required' => 'Choose at least one day of the week.',
            'month_days.required' => 'Choose at least one day of the month.',
            'times.max' => 'A schedule may run at up to '.BackupSetting::MAX_TIMES.' times a day.',
        ]);

        // Normalised rather than trusted: the columns are json, and a sorted,
        // de-duplicated list is what `isDueAt()` reads back.
        $data['targets'] = collect($data['targets'] ?? [])->intersect(BackupArchive::TARGETS)->values()->all();
        $data['weekdays'] = collect($data['weekdays'] ?? [])->map(intval(...))->unique()->sort()->values()->all();
        $data['month_days'] = collect($data['month_days'] ?? [])->map(intval(...))->unique()->sort()->values()->all();
        $data['times'] = collect($data['times'] ?? [])->unique()->sort()->values()->all();

        $setting = BackupSetting::query()->first() ?? new BackupSetting;

        $setting->fill([
            ...$data,
            'updated_by_id' => $request->user()->id,
            // Snapshotted, so "who turned backups off" stays answerable after
            // that person has left.
            'updated_by_name' => $request->user()->name,
        ])->save();

        ActivityLog::record($request->user(), ActivityAction::BackupScheduleChanged, $setting, [
            'enabled' => $setting->is_enabled,
            'frequency' => $setting->frequency,
            'targets' => $setting->targets,
            'times' => $setting->times,
            'keep_for_days' => $setting->keep_for_days,
        ], $request);

        return back()->with('success', 'Backup schedule updated.');
    }

    /**
     * Back up now: one run per requested target, so each archive is its own row
     * with its own progress and its own download.
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'targets' => ['required', 'array', 'min:1'],
            'targets.*' => [Rule::in(BackupArchive::TARGETS), 'distinct'],
            'copy_to_drive' => ['sometimes', 'boolean', self::driveMustBeConfigured()],
        ], [
            'targets.required' => 'Choose at least one thing to back up.',
        ]);

        $targets = collect(BackupArchive::TARGETS)->intersect($data['targets']);

        /*
         * An opt-**out**, not an opt-in: a connected account copies every
         * archive unless this one run says otherwise, so nobody can forget to
         * tick the box on the backup that later turns out to be the one that
         * mattered. The answer is snapshotted onto the run as `drive_status`, so
         * disconnecting the account mid-queue cannot change what it does.
         */
        $copyToDrive = app(GoogleDriveFilesystemFactory::class)->isConfigured()
            && $request->boolean('copy_to_drive', true);

        foreach ($targets as $target) {
            $run = BackupRun::query()->create([
                'user_id' => $request->user()->id,
                'requested_by_name' => $request->user()->name,
                'type' => 'manual',
                'target' => $target,
                'drive_status' => $copyToDrive ? 'queued' : null,
            ]);

            CreateBackup::dispatch($run);

            ActivityLog::record($request->user(), ActivityAction::BackupRequested, $run, [
                'target' => $target,
                'copy_to_drive' => $copyToDrive,
            ], $request);
        }

        $queued = $targets
            ->map(fn (string $target): string => $target === 'files' ? 'uploaded files' : 'database')
            ->join(' and ');

        $mirrored = $copyToDrive ? ' Each archive will also be copied to Google Drive.' : '';

        return back()->with(
            'success',
            "Backup of the {$queued} queued. You will be notified when it is ready.{$mirrored}",
        );
    }

    /**
     * Serve an archive.
     *
     * The pattern match is the whole traversal defence, and it is sufficient for
     * the reason `FilePathFactory` gives about its own paths: every component of
     * every path here was generated by this application from a closed list and a
     * timestamp, so a requested name either is one of those or is not a path this
     * module will serve. Checked **before** the disk is touched.
     */
    public function download(Request $request, string $type, string $date, string $filename): StreamedResponse
    {
        $archive = app(BackupArchive::class);
        $path = "{$type}/{$date}/{$filename}";

        abort_unless($archive->recognises($path) && $archive->disk()->exists($path), 404);

        /*
         * `Downloaded`, reusing the case `ActivityAction::releases()` already
         * describes rather than inventing a backup-shaped one: a dump leaving the
         * server is the most consequential member of that set, not a different
         * kind of act.
         */
        ActivityLog::record(
            $request->user(),
            ActivityAction::Downloaded,
            BackupRun::query()->firstWhere('path', $path),
            ['filename' => $filename, 'target' => $archive->targetOf($filename)],
            $request,
        );

        return $archive->disk()->download($path, $filename);
    }

    /**
     * Mint the confirmation code the delete dialog displays.
     *
     * Its own endpoint rather than `/files/confirm-code`, which would have done
     * the job except that it is gated on `files.delete` — so a backups
     * administrator's codes would have depended on a checkbox in another module.
     * A POST because it writes to the session, and because a GET would be
     * prefetchable, which hands out codes nobody saw.
     */
    public function confirmCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'purpose' => ['required', Rule::in([DeletionConfirmation::PURPOSE_BACKUP])],
        ]);

        return response()->json([
            'code' => $this->confirmation->issue($request, $validated['purpose']),
        ]);
    }

    /**
     * Erase an archive.
     *
     * The code is asserted **before** anything is read or touched, so a wrong
     * code costs nothing and reveals nothing — not even whether the archive
     * exists.
     *
     * It never reaches into the connected Google account. A mirror whose entries
     * disappear when somebody tidies the server is not a mirror, and the dialog
     * says so.
     *
     * The `backup_runs` row **survives**: the listing is driven by the disk, so a
     * deleted archive stops being listed while "a backup was taken at 02:00 on
     * the 4th and it was 61 MB" goes on being answerable.
     */
    public function destroy(Request $request, BackupArchive $archive): RedirectResponse
    {
        $this->confirmation->assert(
            $request,
            DeletionConfirmation::PURPOSE_BACKUP,
            $request->input('confirmation'),
        );

        $data = $request->validate([
            'type' => ['required', Rule::in(BackupArchive::TYPES)],
            'date' => ['required', 'date_format:Y-m-d'],
            'filename' => ['required', 'string', 'max:255'],
        ]);

        $path = "{$data['type']}/{$data['date']}/{$data['filename']}";

        if (! $archive->recognises($path) || ! $archive->disk()->exists($path)) {
            return back()->with('error', 'That backup is no longer on the server.');
        }

        $size = $archive->disk()->size($path);
        $run = BackupRun::query()->firstWhere('path', $path);

        $archive->delete($path);

        ActivityLog::record($request->user(), ActivityAction::BackupDeleted, $run, [
            'filename' => $data['filename'],
            'target' => $archive->targetOf($data['filename']),
            'type' => $data['type'],
            'size' => $size,
        ], $request);

        return back()->with('success', "{$data['filename']} was permanently deleted from this server.");
    }

    /**
     * Copy a date folder's archives — or one named archive — to Drive, and
     * nothing that is already there.
     *
     * The manual counterpart to the copy a run queues for itself: it is how a
     * folder backed up before the account was connected, or whose copy was
     * deleted in Drive, catches up.
     *
     * There is deliberately no "upload again". An archive is written once and
     * never edited, so a copy Drive already holds intact is the same bytes, and
     * re-sending tens of megabytes to replace a file with itself only spends the
     * account's quota and risks leaving two files of one name.
     *
     * Gated on `backups.create` rather than `cloud-backup.write`: *whether* an
     * archive gets an off-site copy is this module's question, and *where it
     * goes* is the other's.
     */
    public function syncToDrive(Request $request, BackupArchive $archive): RedirectResponse
    {
        if (! app(GoogleDriveFilesystemFactory::class)->isConfigured()) {
            return back()->with('error', 'Connect a Google account in Cloud Backup before copying backups there.');
        }

        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'filename' => ['nullable', 'string', 'max:255'],
        ]);

        $files = collect($archive->list())
            ->where('date', $data['date'])
            ->when(
                ($data['filename'] ?? null) !== null,
                fn (Collection $all): Collection => $all->where('filename', $data['filename']),
            );

        if ($files->isEmpty()) {
            return back()->with('error', 'Those backups are no longer on the server.');
        }

        $alreadyRunning = 0;

        $files->each(function (array $file) use (&$alreadyRunning): void {
            $run = $this->runFor($file);

            /*
             * A copy already on its way keeps its state: resetting it to queued
             * would throw away the progress of the upload that is running. The
             * job is still dispatched, because it is unique per run — a pending
             * one swallows this request, while a run left in flight by a job that
             * died is picked up again rather than stuck for good.
             */
            if (in_array($run->drive_status, BackupRun::DRIVE_ACTIVE_STATUSES, true)) {
                $alreadyRunning++;
            } else {
                $run->update(['drive_status' => 'queued', 'drive_progress' => 0, 'drive_error' => null]);
            }

            CopyBackupToGoogleDrive::dispatch($run);
        });

        $what = $files->count() === 1 ? $files->first()['filename'] : $files->count().' archives';

        if ($alreadyRunning === $files->count()) {
            return back()->with('success', "Google Drive is already copying {$what}.");
        }

        return back()->with('success', "Checking {$what} against Google Drive and copying whatever is missing.");
    }

    /**
     * What the store holds, as four answers rather than a table to count.
     *
     * `last_at` is the moment in the newest archive's **name**, not its mtime,
     * for the reason `BackupArchive::takenAt()` exists: an mtime moves when a
     * file is copied or restored, and "your last backup was an hour ago" has to
     * be true of when the backup was *taken*.
     *
     * `next_at` is deliberately a plain projection of the saved schedule and
     * not a promise. It says what the schedule describes; whether a worker and
     * a cron are there to honour it is what the prerequisites strip says, and
     * conflating the two would turn a configuration into a reassurance.
     *
     * @return array<string, mixed>
     */
    private function summary(BackupArchive $archive, BackupSetting $setting): array
    {
        $all = collect($archive->list());
        $newest = $all->first();

        return [
            'count' => $all->count(),
            'size' => (int) $all->sum('size'),
            'last_at' => $newest === null ? null : $newest['taken_at'],
            'last_target' => $newest['target'] ?? null,
            'database_at' => $all->firstWhere('target', 'database')['taken_at'] ?? null,
            'files_at' => $all->firstWhere('target', 'files')['taken_at'] ?? null,
            'next_at' => $setting->is_enabled ? $setting->nextRunAfter(now())?->toDateTimeString() : null,
            'enabled' => (bool) $setting->is_enabled,
        ];
    }

    /**
     * The Drive copy state of the archives on this page, keyed by filename.
     *
     * The listing comes from the filesystem, so it carries no run id; matching
     * on the filename is what lets a stored archive show whether its copy
     * reached Drive. Scoped to the dates actually on screen, so the lookup does
     * not grow with history.
     *
     * @param  list<string>  $dates
     * @return array<string, string>
     */
    private function driveStates(array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        return BackupRun::query()
            ->whereNotNull('drive_status')
            ->whereNotNull('path')
            ->where(function ($query) use ($dates): void {
                foreach ($dates as $date) {
                    $query->orWhere('path', 'like', "%/{$date}/%");
                }
            })
            ->get(['path', 'drive_status'])
            ->mapWithKeys(fn (BackupRun $run): array => [basename($run->path) => $run->drive_status])
            ->all();
    }

    /**
     * How much of each date folder is on Drive, as "copied of total".
     *
     * An archive with no run row, or whose run never reached `completed`, is
     * simply not copied — the honest reading, since a folder card can only claim
     * to be on Drive for the files that actually are. `in_flight` is what the
     * card shows as copying and what stops a second request being queued over
     * the first.
     *
     * @param  Collection<int, array<string, mixed>>  $files
     * @param  list<string>  $dates
     * @return array<string, array{copied: int, total: int, in_flight: int}>
     */
    private function driveFolderStates(Collection $files, array $dates): array
    {
        $states = $this->driveStates($dates);

        return $files->whereIn('date', $dates)
            ->groupBy('date')
            ->map(fn (Collection $folderFiles): array => [
                'copied' => $folderFiles->filter(
                    fn (array $file): bool => ($states[$file['filename']] ?? null) === 'completed',
                )->count(),
                'total' => $folderFiles->count(),
                'in_flight' => $folderFiles->filter(
                    fn (array $file): bool => in_array(
                        $states[$file['filename']] ?? null,
                        BackupRun::DRIVE_ACTIVE_STATUSES,
                        true,
                    ),
                )->count(),
            ])
            ->all();
    }

    /**
     * Ask Drive what it actually holds for one date folder, and correct the
     * recorded state from the answer.
     *
     * Without this a copy deleted in Drive would read as "On Drive" for good:
     * nothing else ever looks. Deliberately one folder at a time and never on
     * the folder list, because it costs a round trip per archive — and a Drive
     * error leaves the recorded state exactly as it was, because "the lookup
     * failed" is not "the copy is gone".
     *
     * @return array<string, bool>
     */
    private function verifyAgainstDrive(string $folder, BackupArchive $archive): array
    {
        $mirror = app(GoogleDriveBackupMirror::class);

        /*
         * Driven by the archives on the disk rather than by the runs, so an
         * archive with no run behind it is still answered for. Asking only the
         * runs would report every one of them as missing from Drive whether or
         * not it is there.
         */
        $runs = BackupRun::query()
            ->whereNotNull('path')
            ->where('path', 'like', "%/{$folder}/%")
            ->get()
            ->keyBy('path');

        $checked = [];

        foreach (collect($archive->list())->where('date', $folder) as $file) {
            $path = "{$file['type']}/{$file['date']}/{$file['filename']}";

            try {
                $present = $mirror->hasCopy($path);
            } catch (Throwable) {
                continue;
            }

            $checked[$file['filename']] = $present;
            $run = $runs->get($path);

            if ($run === null) {
                continue;
            }

            if (! $present && $run->drive_status === 'completed') {
                $run->update([
                    'drive_status' => 'failed',
                    'drive_error' => 'The copy is no longer in Google Drive.',
                ]);

                continue;
            }

            /*
             * A copy that is there, on a run that still says it is on its way,
             * is a run whose job died between finishing the upload and saying so
             * — a worker restart, an OOM — and nothing else would ever move it
             * off "Copying". It is only ever settled on evidence: hasCopy()
             * matches the size, so an upload still in flight does not qualify.
             *
             * A run in any other state is left alone. Promoting one that failed,
             * or that never claimed anything, would paper over a copy that was
             * never recorded as finished.
             */
            if ($present && in_array($run->drive_status, BackupRun::DRIVE_ACTIVE_STATUSES, true)) {
                $run->update([
                    'drive_status' => 'completed',
                    'drive_progress' => 100,
                    'drive_completed_at' => now(),
                    'drive_error' => null,
                ]);
            }
        }

        return $checked;
    }

    /**
     * The run that owns a stored archive, or a stand-in for one.
     *
     * An archive from before this feature — or from a restored storage folder —
     * has no run behind it, and the copy job works from a run. Recording one as
     * already completed is the truth about that file: it exists, at that path,
     * with that size.
     *
     * @param  array{type: string, target: string, date: string, filename: string, size: int, created_at: string}  $file
     */
    private function runFor(array $file): BackupRun
    {
        $path = "{$file['type']}/{$file['date']}/{$file['filename']}";
        $run = BackupRun::query()->firstOrNew(['path' => $path]);

        if (! $run->exists) {
            /*
             * forceFill because the timestamps are not fillable, and the
             * stand-in has to carry the archive's **own** moment: the
             * notification's link is built from `created_at`, and a row stamped
             * today would point at a folder the archive is not in.
             */
            $takenAt = $this->archivedAt($file);

            $run->forceFill([
                'type' => $file['type'],
                'target' => $file['target'],
                'status' => 'completed',
                'progress' => 100,
                'size' => $file['size'],
                'completed_at' => $takenAt,
                'created_at' => $takenAt,
                'updated_at' => $takenAt,
            ])->save();
        }

        return $run;
    }

    /**
     * When an archive was taken, read off the name it was filed under rather
     * than the file's modification time.
     *
     * The two are not the same thing: a restored or copied `storage/` folder
     * carries today's mtime on a dump from months ago, and it is the dated
     * folder an archive lives in that the page and the notifications navigate by.
     *
     * @param  array{type: string, target: string, date: string, filename: string, size: int, created_at: string}  $file
     */
    private function archivedAt(array $file): CarbonImmutable
    {
        /*
         * Asked of `BackupArchive`, which is where this already had to be
         * answered: `backups:prune` ages an archive by the moment in its name,
         * and two readings of that one fact is how a retention window and a
         * notification link end up disagreeing about what day a backup was
         * taken on.
         *
         * PATH_PATTERN guarantees the digits, not that they make a real moment,
         * so the dated folder is the fallback.
         */
        return BackupArchive::takenAt($file['filename'])
            ?? CarbonImmutable::parse($file['date'])->startOfDay();
    }

    /**
     * Refuses a copy that could not happen.
     *
     * The Backup now tick is hidden without a connected account, so reaching
     * this means the request came from somewhere else and asked for something
     * impossible — which is exactly why the rule exists rather than the page
     * being trusted to have hidden the control.
     */
    private static function driveMustBeConfigured(): callable
    {
        return function (string $attribute, mixed $value, callable $fail): void {
            if (filter_var($value, FILTER_VALIDATE_BOOLEAN)
                && ! app(GoogleDriveFilesystemFactory::class)->isConfigured()) {
                $fail('Connect a Google account in Cloud Backup before asking backups to copy there.');
            }
        };
    }
}
