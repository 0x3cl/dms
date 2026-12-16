<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The words inside one version of one file.
 *
 * Derived from the bytes, like a thumbnail — not a record of something that
 * happened — which is why the foreign key cascades and nothing here is
 * snapshotted.
 */
class FileText extends Model
{
    protected $fillable = ['file_id', 'version', 'source', 'characters', 'body', 'extracted_at'];

    protected $casts = [
        'version' => 'integer',
        'characters' => 'integer',
        'extracted_at' => 'datetime',
    ];

    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }

    /**
     * A short passage around the first match, for a search result.
     *
     * Built here rather than in a template because it is a property of the
     * stored text, and because the one thing it must do is **not** be rendered
     * as markup: it is returned as plain characters, and the page interpolates
     * it as text.
     */
    public function excerptFor(string $term, int $radius = 90): ?string
    {
        if ($term === '' || $this->body === null) {
            return null;
        }

        $position = mb_stripos($this->body, $term);

        if ($position === false) {
            return mb_substr($this->body, 0, $radius * 2).(mb_strlen($this->body) > $radius * 2 ? '…' : '');
        }

        $start = max(0, $position - $radius);
        $passage = mb_substr($this->body, $start, $radius * 2 + mb_strlen($term));

        return ($start > 0 ? '…' : '').$passage.($start + mb_strlen($passage) < mb_strlen($this->body) ? '…' : '');
    }
}
