<?php

namespace App\Models;

use App\Contracts\StoredBytes;
use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A picture a document holds while it is being edited.
 *
 * Deliberately thin, like `FileEditDraft` beside it, and for a sharper reason:
 * **an image is never an authorization subject.** `AccessResolver` has not
 * heard of this class and must not: whoever may read the file may see the
 * pictures in it, resolved against the `File` — or, for a tracked file, against
 * its `Document` — exactly as the bytes themselves are. A second subject would
 * be a second door to one document's contents, which is the thing that resolver
 * exists to prevent.
 *
 * It implements `StoredBytes` for the same reason `FileVersion` does: serving
 * it is then the one streaming path every other byte in this application takes,
 * rather than a ninth place that opens a file handle.
 *
 * @property string $public_id
 * @property string $sha256
 * @property string $storage_path
 * @property string $mime_type
 */
class FileEditorImage extends Model implements StoredBytes
{
    use HasPublicId;

    protected $fillable = [
        'file_id', 'public_id', 'sha256', 'disk', 'storage_path',
        'mime_type', 'extension', 'size_bytes', 'created_by_id',
    ];

    protected $casts = ['size_bytes' => 'integer'];

    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    // ------------------------------------------------------------ StoredBytes

    public function diskName(): string
    {
        return (string) ($this->disk ?: 'documents');
    }

    public function storagePath(): string
    {
        return (string) $this->storage_path;
    }

    public function mimeType(): string
    {
        return (string) ($this->mime_type ?: 'application/octet-stream');
    }

    public function extensionName(): string
    {
        return (string) ($this->extension ?: 'png');
    }

    /**
     * What a download would be called.
     *
     * The uploader's own filename is deliberately not kept: it is metadata
     * about a picture inside somebody's document, nothing renders it, and
     * these bytes are only ever served inline.
     */
    public function downloadName(): string
    {
        return $this->public_id.'.'.$this->extensionName();
    }

    public function checksumValue(): ?string
    {
        return $this->sha256;
    }

    public function sizeBytes(): int
    {
        return (int) $this->size_bytes;
    }

    public function modifiedAt(): ?Carbon
    {
        return $this->updated_at;
    }

    /**
     * No thumbnail, ever.
     *
     * A thumbnail is for a listing, and an image inside a document is never
     * listed — it is drawn at the size the document gives it, in the document.
     */
    public function hasThumbnail(): bool
    {
        return false;
    }

    public function thumbnailPath(): string
    {
        return '';
    }

    public function versionNumber(): int
    {
        // An image has no history: a replaced picture is a different image in
        // a new version of the document, which is where the history lives.
        return 1;
    }
}
