<?php

namespace App\Models;

use App\Enums\EditorFormat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's unsaved work on one file.
 *
 * Deliberately thin. A draft decides nothing: `AccessResolver` has never heard
 * of it, no byte is ever served from it, and no trail records it — see the
 * migration for why a draft is not a version. What it holds is text and the
 * version number it was typed against.
 *
 * @property int $base_version
 * @property string $body
 */
class FileEditDraft extends Model
{
    protected $fillable = ['file_id', 'user_id', 'base_version', 'format', 'orientation', 'paper', 'body', 'saved_at'];

    protected $casts = [
        'format' => EditorFormat::class,
        'base_version' => 'integer',
        'saved_at' => 'datetime',
    ];

    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Has the file moved on since this draft was opened?
     *
     * The editor states this and never resolves it: whether an afternoon's
     * typing or somebody else's replacement is the one to keep is not a
     * question a program can answer, and guessing it loses work either way.
     */
    public function isStale(File $file): bool
    {
        return $this->base_version !== $file->versionNumber();
    }
}
