<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Support\Notifier;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

/**
 * Documents tagged on you that you have not acknowledged.
 *
 * The dashboard has carried a "Not acknowledged" card from the start and
 * nothing ever chased it, which made it a list rather than a queue — and the
 * acknowledgement is the one fact in this application only the reader can
 * assert, so nothing else will ever clear it.
 *
 * **One notification for the batch, never one per document.** Somebody
 * returning from leave with eleven unacknowledged documents would otherwise
 * get eleven rows in the bell and eleven emails, which is the shape that
 * teaches people to file this application's mail away unread — and losing
 * that channel costs the office the one way of reaching somebody who is not
 * in the app. The row says how many and names a few; the register is where
 * the list belongs.
 *
 * **It has no actor**, and is not given one. `actor_name` is omitted rather
 * than set to "System", for the reason {@see BackupRunReported} gives: the
 * bell builds a face from the name, and `avatar.js` would cheerfully put
 * "SY" in a circle beside a column of real colleagues.
 */
class DocumentsAwaitingYou extends Notification
{
    use Queueable;

    /** @param  Collection<int, \App\Models\Document>  $documents */
    public function __construct(private readonly Collection $documents) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return Notifier::channelsFor($notifiable);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $count = $this->documents->count();

        return [
            'message' => $count === 1
                ? 'A document is waiting for you to acknowledge it: '.$this->documents->first()->code.'.'
                : $count.' documents are waiting for you to acknowledge them.',
            /*
             * The register's own "Shared with me" tab, which is where the
             * whole list is. Not the dashboard: its card shows five, and a
             * notification that takes somebody to a truncated view of the
             * thing it is about is one they have to leave again.
             */
            'url' => route('documents.index').'?tab=shared',
            'icon' => NotificationKind::Awaiting->icon(),
            'kind' => NotificationKind::Awaiting->value,
            'awaiting_count' => $count,
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->toArray($notifiable));
    }

    /**
     * The codes, and no titles.
     *
     * A tracking code is the handle the office quotes and says nothing about
     * what a document contains, where a title in an email is a copy of that
     * sentence on a mail server and on a lock screen. The same reasoning
     * withholds a confidential document's title in {@see
     * PrivateDocumentShared} — applied to the whole batch here, because a
     * digest cannot sensibly explain which of its lines is which.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $count = $this->documents->count();

        $mail = (new MailMessage)
            ->subject($count === 1
                ? 'A document is waiting for you to acknowledge it'
                : $count.' documents are waiting for you to acknowledge them')
            ->greeting('Hello '.($notifiable->first_name ?: $notifiable->name).',')
            ->line($count === 1
                ? 'One document has been shared with you and not yet acknowledged.'
                : $count.' documents have been shared with you and not yet acknowledged.')
            ->line('Acknowledging is something only you can do — it is how the trail records that the document reached you.');

        foreach ($this->documents->take(10) as $document) {
            $mail->line('· '.$document->code);
        }

        if ($count > 10) {
            $mail->line('…and '.($count - 10).' more.');
        }

        return $mail
            ->action('Open the register', route('documents.index').'?tab=shared')
            ->line('You can turn these emails off on your account page.');
    }
}
