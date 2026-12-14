<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unsaved work in the document editor, which is not a version of anything.
 *
 * The editor has two buttons and they are two different promises. **Autosave**
 * keeps what somebody has typed so a closed tab, a flat battery or a stray
 * navigation does not lose an afternoon; **Save this version** ends an edit and
 * supersedes the file's bytes. Collapsing them was the tempting shape and it is
 * wrong in both directions: autosaving into `FileManager::replace()` would
 * write a version every two seconds — a history of keystrokes, in a register
 * whose version list and audit trail are read by people — while keeping a draft
 * only in the browser means the work exists in exactly one place, which is the
 * place that crashes.
 *
 * So a draft is **its own row, and never a `files` row or a `file_versions`
 * one**. Nothing resolves against it, nothing serves bytes from it, no trail
 * records it, and a draft that is never committed changes nothing about the
 * file: the version somebody else downloads is still the one on `files`. That
 * is the property that makes autosaving safe to do silently.
 *
 * ## One draft per person per file
 *
 * `unique(file_id, user_id)` — a draft is the author's own unsaved work, and
 * the alternative is a shared draft, which is collaborative editing. This
 * application has no mechanism for two cursors in one document, so a shared
 * draft would mean one person's half-finished sentence becoming another
 * person's starting point with nothing on screen saying so, and whoever
 * committed last silently discarding the other's work. Private drafts make the
 * conflict visible instead: the second person's base version has moved, and
 * `base_version` is what the editor reads to say so.
 *
 * Both keys **cascade**, which is the rule this schema already states: a child
 * is cascaded only where it is meaningless without its parent. A draft is not a
 * record of something that happened — that is what `activity_logs` is, and a
 * commit writes to it through `FileManager::replace()` like every other
 * replacement. A draft of a purged file is editing nobody can open, and a draft
 * belonging to an erased account is text nobody can claim or commit. Neither is
 * history worth outliving its subject.
 *
 * No soft delete, for the same reason: discarding a draft is the person saying
 * they do not want it, and a trash for text somebody deliberately threw away is
 * a second place their unfinished writing survives.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_edit_drafts', function (Blueprint $table) {
            $table->id();

            $table->foreignId('file_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            /*
             * Which version this draft was opened against.
             *
             * The editor is not the only door to a file's bytes: somebody
             * holding a manage share can replace it from My Files, and a
             * tracked document's uploader can replace it from the edit form,
             * while a draft sits here. Without this column the editor would
             * commit an afternoon's typing over a version it had never seen,
             * and the version history would read as though the newer bytes had
             * simply been reverted by hand.
             *
             * It is the version **number** rather than a key into
             * `file_versions`, because the current version deliberately has no
             * row there — the `files` row is the current version, which is the
             * whole shape of the versioning in this application.
             */
            $table->unsignedSmallInteger('base_version');

            /*
             * What `body` is: a sanitised HTML fragment, or the file's own
             * characters. Stored rather than derived from the extension,
             * because a replacement is free to change the format underneath a
             * draft, and re-reading an HTML draft as plain text would show
             * somebody their own markup.
             */
            $table->string('format', 8);

            /*
             * `longText` rather than `text`, which tops out at 64 KB — a
             * fifteen-page memorandum in this editor's markup passes that
             * comfortably, and a draft truncated by the column is the exact
             * failure autosaving exists to prevent. Bounded at the request
             * instead, where the limit can be stated to the person; images are
             * dropped by `EditorHtml`, which is what keeps a body from being
             * megabytes of base64.
             */
            $table->longText('body');

            /*
             * When the autosave last succeeded, which the editor renders
             * verbatim — "Draft saved 14:32". `updated_at` would do the same
             * job until the day something else touches the row, and a
             * timestamp a person reads should not be a side effect.
             */
            $table->timestamp('saved_at')->nullable();
            $table->timestamps();

            $table->unique(['file_id', 'user_id']);
            // "Does this person have unsaved work anywhere" — the question the
            // file listing and the editor's own banner both ask.
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_edit_drafts');
    }
};
