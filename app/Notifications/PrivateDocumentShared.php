<?php

namespace App\Notifications;

use App\Enums\DocumentVisibility;
use App\Enums\NotificationKind;
use App\Models\Document;
use App\Models\User;
use App\Support\Notifier;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PrivateDocumentShared extends Notification
{
    use Queueable;

    public $document;

    public $sender;

    /**
     * Create a new notification instance.
     */
    public function __construct(Document $document, User $sender)
    {
        $this->document = $document;
        $this->sender = $sender;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        // The bell, the live update, and — where the account has an address
        // and has not turned it off — an email. One statement of that rule,
        // in Notifier, and mail last so a mail server cannot cost the row.
        return Notifier::channelsFor($notifiable);
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'document_id' => $this->document->id,
            'document_title' => $this->document->title,
            'sender_name' => $this->sender->name,
            'message' => "{$this->sender->name} shared the document '{$this->document->title}' with you.",
            'url' => route('documents.view', $this->document->code),
            // What this row is about, as a slug: the bell reads the wording,
            // the symbol and the colour off it, so correcting any of those
            // never has to be applied to rows already written.
            'kind' => NotificationKind::Shared->value,
            /*
             * The sender's face, snapshotted beside their name for the reason
             * every audit row snapshots its actor: a notification says what
             * happened and when, so it must still render after that account is
             * closed, and must not silently change when somebody edits their
             * profile. Neither value is a credential — a seed is an arbitrary
             * token the person picked, and the image path is already served to
             * anyone who can see them in a list.
             */
            'actor_name' => $this->sender->name,
            'actor_profile_image' => $this->sender->profile_image,
            'actor_avatar_seed' => $this->sender->avatar_seed,
        ];
    }

    /**
     * The one notification that is genuinely time-critical: until it is read,
     * the document has reached nobody.
     *
     * **The title is withheld from a confidential document.** Everything else
     * here is addressed to somebody who may open the document, so saying what
     * it is called tells them nothing they cannot already see — but an email
     * is a copy of that sentence on a mail server, in a mailbox, and on a
     * phone's lock screen, none of which this application controls, and
     * `confidential` is the level whose whole meaning is that its contents do
     * not travel. The tracking code is the handle in that case, which is what
     * a tracking code is for.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $confidential = $this->document->visibility === DocumentVisibility::Confidential;

        return (new MailMessage)
            ->subject($confidential
                ? 'A confidential document was shared with you — '.$this->document->code
                : 'A document was shared with you — '.$this->document->code)
            ->greeting('Hello '.($notifiable->first_name ?: $notifiable->name).',')
            ->line($this->sender->name.' shared a document with you on DocTrack.')
            ->line($confidential
                ? 'Tracking code: '.$this->document->code.' (confidential — open it in DocTrack to see what it is).'
                : '**'.$this->document->title.'** · '.$this->document->code)
            ->action('Open the document', route('documents.view', $this->document->code))
            ->line('You are receiving this because you were named on the document. You can turn these emails off on your account page.');
    }

    /**
     * The same four keys `toArray()` stores.
     *
     * One shape rather than two: a second serializer is how a field nobody
     * meant to expose ends up on a channel. Nothing here is a credential.
     */
    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->toArray($notifiable));
    }
}
