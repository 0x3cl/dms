<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\File;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Changing a document's level from the form that filed it.
 *
 * The level was an upload-time decision, and the omission protected nothing:
 * the same change was already reachable from My Files, where "Change privacy"
 * on a tracked file goes through `DocumentRegistrar::reclassify()`. So the one
 * screen named after editing a document was the one that could not correct its
 * classification.
 *
 * What these tests hold is that the edit form is the *same* act and not a
 * second one. It goes through that registrar, so every consequence of a
 * reclassification follows it here too — both columns written, the trail row,
 * the link answered — and `documents.share` gates it, because deciding who may
 * open a document is what that grant names.
 */
class DocumentReclassificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
    }

    private function file(Document $document): File
    {
        return File::query()->findOrFail($document->file_id);
    }

    private function fileADocument(User $uploader, string $visibility = 'public'): Document
    {
        $this->actingAs($uploader)->post('/documents', [
            'title' => 'Memo',
            'document_type_id' => DocumentType::query()->where('code', 'MEMO')->value('id'),
            'visibility' => $visibility,
            'file' => UploadedFile::fake()->create('memo.pdf', 16, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        return Document::query()->latest('id')->firstOrFail();
    }

    public function test_the_uploader_can_reclassify_from_the_edit_form(): void
    {
        $uploader = User::factory()->superadmin()->create();
        $document = $this->fileADocument($uploader, 'public');

        $this->actingAs($uploader)->put("/documents/{$document->id}", [
            'title' => $document->title,
            'document_type_id' => $document->document_type_id,
            'visibility' => 'confidential',
            'recipients' => [],
            'comments_enabled' => true,
        ])->assertSessionHasNoErrors();

        // Both columns, because the file's own value is what governs the bytes
        // the moment the document stops doing so.
        $this->assertSame('confidential', $document->fresh()->visibility->value);
        $this->assertSame('confidential', $this->file($document)->fresh()->visibility->value);

        // And the trail says it happened, in the words of what it was and
        // what it became.
        $this->assertTrue($document->logs()->where('action', 'reclassified')->exists());

        // A confidential document has no link, ever — including one minted
        // automatically when it was public.
        $this->assertFalse(
            $document->shareLinks()->whereNull('revoked_at')->exists(),
            'a live link must not survive a reclassification to confidential',
        );
    }

    /**
     * Widening is the other direction, and it has to mint a link: a public
     * document's printed label encodes one, so a level that may have a link
     * and does not is a label pointing at nothing.
     */
    public function test_widening_to_public_gives_the_document_a_link_again(): void
    {
        $uploader = User::factory()->superadmin()->create();
        $document = $this->fileADocument($uploader, 'confidential');

        $this->assertFalse($document->shareLinks()->whereNull('revoked_at')->exists());

        $this->actingAs($uploader)->put("/documents/{$document->id}", [
            'title' => $document->title,
            'document_type_id' => $document->document_type_id,
            'visibility' => 'public',
            'comments_enabled' => true,
        ])->assertSessionHasNoErrors();

        $this->assertSame('public', $document->fresh()->visibility->value);
        $this->assertTrue($document->fresh()->shareLinks()->whereNull('revoked_at')->exists());
    }

    /**
     * The level in force after the save is what the tagging is judged
     * against, so moving a public document to private and naming its readers
     * is one save rather than two.
     */
    public function test_the_new_level_is_what_decides_whether_tagging_is_read(): void
    {
        $uploader = User::factory()->superadmin()->create();
        $reader = User::factory()->create();
        $document = $this->fileADocument($uploader, 'public');

        $this->actingAs($uploader)->put("/documents/{$document->id}", [
            'title' => $document->title,
            'document_type_id' => $document->document_type_id,
            'visibility' => 'private',
            'recipients' => [$reader->id],
            'comments_enabled' => true,
        ])->assertSessionHasNoErrors();

        $this->assertSame('private', $document->fresh()->visibility->value);
        $this->assertTrue(
            $document->fresh()->recipients()->whereKey($reader->id)->exists(),
            'a reader named in the same save as the level that tags them must be tagged',
        );
    }

    /**
     * An unchanged level is a no-op, which is what keeps every ordinary edit
     * off the trail and leaves a circulating URL alone.
     */
    public function test_an_unchanged_level_writes_no_trail_row_and_keeps_the_link(): void
    {
        $uploader = User::factory()->superadmin()->create();
        $document = $this->fileADocument($uploader, 'public');
        $token = $document->shareLinks()->whereNull('revoked_at')->value('token');

        $this->actingAs($uploader)->put("/documents/{$document->id}", [
            'title' => 'Memo, corrected',
            'document_type_id' => $document->document_type_id,
            'visibility' => 'public',
            'comments_enabled' => true,
        ])->assertSessionHasNoErrors();

        $this->assertSame('Memo, corrected', $document->fresh()->title);
        $this->assertFalse($document->logs()->where('action', 'reclassified')->exists());
        $this->assertSame($token, $document->fresh()->shareLinks()->whereNull('revoked_at')->value('token'));
    }

    /**
     * And it is gated on `documents.share`, not on being able to edit.
     *
     * Widening to public is the broadest share this application can make, and
     * narrowing to confidential revokes a URL other people are holding.
     * Neither belongs to a role that may only correct a title.
     */
    public function test_a_role_that_cannot_share_cannot_reclassify(): void
    {
        $uploader = User::factory()->superadmin()->create();
        $document = $this->fileADocument($uploader, 'public');

        $editor = User::factory()->create();
        $editor->roles()->first()?->permissions()->detach();
        $role = $editor->roles()->first();
        $role?->givePermissionTo(['documents.read', 'documents.write']);
        $document->update(['user_id' => $editor->id]);

        $this->actingAs($editor)->put("/documents/{$document->id}", [
            'title' => $document->title,
            'document_type_id' => $document->document_type_id,
            'visibility' => 'confidential',
            'comments_enabled' => true,
        ])->assertSessionHas('error', 'Your role cannot change who a document is shared with.');

        $this->assertSame('public', $document->fresh()->visibility->value);
        $this->assertFalse($document->logs()->where('action', 'reclassified')->exists());
    }
}
