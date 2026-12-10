<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Models\BackupRun;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/**
 * A backup, or its off-site copy, finished or failed.
 *
 * One class for all four outcomes, modelled on {@see DocumentAccessDecided},
 * and for the reason that one gives: one shape rather than four, because a
 * second serializer is how a field nobody meant to expose ends up on a channel.
 * The kind and the sentence are the only things that vary, and both are handed
 * in by the caller — the job already knows which of the four it is holding, and
 * working it back out of the row here would be a second reading of the same
 * fact.
 *
 * ## An automatic run has no actor, and is not given one
 *
 * `actor_name` is omitted entirely rather than set to `'System'`. The bell
 * builds a face from the name — and `avatar.js` would cheerfully derive initials
 * for a word that is not a person, putting "SY" in a circle beside a column of
 * real colleagues. A row with no actor renders the kind badge alone, which is
 * honest about knowing nothing, and is the behaviour
 * `NotificationController::feedFor()` already has for older rows.
 *
 * Nothing here is a credential: no path outside the archive folder, no token, no
 * Drive file id.
 */
class BackupRunReported extends Notification
{
    use Queueable;

    public function __construct(
        private readonly BackupRun $run,
        private readonly NotificationKind $kind,
        private readonly string $message,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'message' => $this->message,
            /*
             * The date folder rather than the Backups page's top level, so the
             * row opens on the archive it is about. `destinationFor()` never has
             * to rebuild this — every backup notification stores a real `url`,
             * exactly as `shared` and `access_granted` do.
             */
            'url' => route('backups.index').'?folder='.$this->run->folder(),
            'icon' => $this->kind->icon(),
            'kind' => $this->kind->value,
            /*
             * Snapshotted on the run when it was created, and absent for a
             * scheduled one. The face is taken from the live account and is
             * simply missing once that account is gone — the same arrangement an
             * answered access request has.
             */
            'actor_name' => $this->run->requested_by_name,
            'actor_profile_image' => $this->run->user?->profile_image,
            'actor_avatar_seed' => $this->run->user?->avatar_seed,
            'backup_run_id' => $this->run->id,
            'backup_filename' => $this->run->filename(),
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->toArray($notifiable));
    }
}
