<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One attempt to produce one archive.
 *
 * A run is **per target**, not per request: asking for the database and the
 * files produces two runs and two archives. They fail independently, they take
 * very different lengths of time, and one honest failure beside one success is a
 * better answer than a single row that cannot say which half worked.
 *
 * The row is **not** the archive listing. That is read from the disk, so a
 * deleted archive stops being listed while this row goes on answering "a backup
 * was taken at 02:00 on the 4th and it was 61 MB". The two are joined by
 * basename where the page needs to show what happened to a particular file.
 */
class BackupRun extends Model
{
    /** Statuses still expected to move on their own. */
    public const ACTIVE_STATUSES = ['queued', 'processing'];

    /** Drive copy states still expected to move on their own. */
    public const DRIVE_ACTIVE_STATUSES = ['queued', 'uploading'];

    protected $fillable = [
        'user_id', 'requested_by_name', 'type', 'target', 'status', 'progress',
        'path', 'size', 'error', 'started_at', 'completed_at',
        'drive_status', 'drive_progress', 'drive_file_id', 'drive_error', 'drive_completed_at',
    ];

    protected $casts = [
        'progress' => 'integer',
        'size' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'drive_progress' => 'integer',
        'drive_completed_at' => 'datetime',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isAutomatic(): bool
    {
        return $this->user_id === null;
    }

    /** The date folder this run's archive belongs to. */
    public function folder(): string
    {
        return ($this->created_at ?? now())->format('Y-m-d');
    }

    public function filename(): ?string
    {
        return $this->path ? basename($this->path) : null;
    }

    /**
     * What a subscriber to the `backups` channel is told.
     *
     * **The raw `error` is deliberately absent.** `mysqldump` writes its
     * complaints to stderr, and those routinely name the database host, port and
     * user; the row keeps the full text and the page renders it from the `runs`
     * prop, which came through the controller. A broadcast payload is the one
     * place in this application that is not shaped by a controller, so it is the
     * one place that must not be trusted to be narrow by accident.
     *
     * @return array<string, mixed>
     */
    public function toBroadcastArray(): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'type' => $this->type,
            'target' => $this->target,
            'status' => $this->status,
            'progress' => $this->progress,
            'date' => $this->folder(),
            'filename' => $this->filename(),
            'size' => $this->size,
            // Enough for the page to show that it failed, and nothing about where.
            'failed' => $this->status === 'failed',
            'drive_status' => $this->drive_status,
            'drive_progress' => $this->drive_progress,
            'drive_failed' => $this->drive_status === 'failed',
        ];
    }
}
