<?php

namespace App\Notifications;

use App\Enums\AccessRequestStatus;
use App\Enums\NotificationKind;
use App\Models\AccessRequest;
use App\Support\Notifier;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Your request was answered.
 *
 * The `url` differs by outcome on purpose. A granted request points at the
 * document, which the requester can now open. A declined one points at the
 * dashboard — `NotificationController::read()` redirects to whatever is in
 * `url`, so sending a declined requester to the document would bounce them
 * straight back into the refusal they were just given.
 */
class DocumentAccessDecided extends Notification
{
    use Queueable;

    public function __construct(private readonly AccessRequest $request) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return Notifier::channelsFor($notifiable);
    }

    /**
     * An answer, which is the thing the requester has no other way to learn:
     * a refusal in particular is indistinguishable from silence until it is
     * read, and silence is what makes somebody ask the wrong person twice.
     *
     * The destination follows the row's, for the reason the row's differs by
     * outcome — a declined requester sent to the document would bounce
     * straight back into the refusal they were just given.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $granted = $this->request->status === AccessRequestStatus::Granted;

        $mail = (new MailMessage)
            ->subject($granted
                ? 'You can now open '.$this->request->document_code
                : 'Your request to open '.$this->request->document_code.' was declined')
            ->greeting('Hello '.($notifiable->first_name ?: $notifiable->name).',')
            ->line($granted
                ? $this->request->decided_by_name.' has given you access to '.$this->request->document_code.'.'
                : $this->request->decided_by_name.' declined your request to open '.$this->request->document_code.'.');

        return $mail
            ->action($granted ? 'Open the document' : 'See the answer', $granted
                ? route('documents.view', ['code' => $this->request->document_code])
                : route('documents.index').'?requests=outgoing')
            ->line('You can turn these emails off on your account page.');
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $granted = $this->request->status === AccessRequestStatus::Granted;

        return [
            'message' => $granted
                ? "You can now open {$this->request->document_code}."
                : "Your request to open {$this->request->document_code} was declined.",
            /*
             * Where the row takes its reader, and the two answers differ.
             *
             * A **yes** means they can open the document now, so the
             * document is the point. A **no** sent them to the dashboard,
             * which is a dead end: it says nothing about which request was
             * refused, carries no note from whoever refused it, and leaves
             * them nothing to do. Their own outgoing list has all three, so
             * that is where a refusal belongs — the parameter opens the
             * panel on that tab. See AccessRequestsMenu.
             */
            'url' => $granted
                ? route('documents.view', ['code' => $this->request->document_code])
                : route('documents.index').'?requests=outgoing',
            'icon' => $granted ? 'fa-solid fa-lock-open' : 'fa-solid fa-circle-xmark',
            // A yes and a no are two kinds, not one with a flag: they are read
            // at a glance in a list, and the colour is the thing being read.
            'kind' => ($granted ? NotificationKind::AccessGranted : NotificationKind::AccessDeclined)->value,
            // Who answered, snapshotted on the request when the decision was
            // made. The face comes from the live account, and is simply absent
            // once that account is gone.
            'actor_name' => $this->request->decided_by_name,
            'actor_profile_image' => $this->request->decider?->profile_image,
            'actor_avatar_seed' => $this->request->decider?->avatar_seed,
            'access_request_id' => $this->request->id,
        ];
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
