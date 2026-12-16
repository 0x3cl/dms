<?php

namespace App\Models;

use App\Enums\DocumentRelation as Kind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One directed statement: this document stands thus to that one.
 *
 * See the migration for why the row is stored once and read in two
 * directions, and why both foreign keys cascade where almost everything else
 * here nulls.
 */
class DocumentRelation extends Model
{
    protected $fillable = [
        'from_document_id', 'to_document_id', 'kind', 'created_by', 'created_by_name',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['kind' => Kind::class];
    }

    /** @return BelongsTo<Document, $this> */
    public function from(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'from_document_id');
    }

    /** @return BelongsTo<Document, $this> */
    public function to(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'to_document_id');
    }
}
