<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as Notifications;
use Throwable;

/**
 * Sending a notification, where failing to send one is never a failure of the
 * thing being notified about.
 *
 * This is {@see Realtime} applied to the other announcement channel, and for
 * the same reason read twice over.
 *
 * **A notification is sent inside the request that caused it.** Nothing here
 * implements `ShouldQueue`, deliberately: queued, the bell would stay empty
 * until a worker ran, which on an installation with no supervised
 * `queue:work` is never. So the send happens synchronously in the middle of
 * tagging somebody on a document, answering an access request, or finishing a
 * backup — and every channel it uses can throw out of there. Reverb being
 * down throws from `broadcast`; an SMTP host that is wrong, slow or simply
 * unreachable throws from `mail`, after a connection timeout measured in
 * tens of seconds.
 *
 * Unguarded, that means the *share* fails because the *announcement* of it
 * failed — the document is tagged, the row is written, the transaction has
 * committed, and the person who filed it is shown an error. That is the
 * defect shape this codebase keeps naming: the symptom accuses the wrong
 * thing, and the obvious reading of it ("sharing is broken") sends somebody
 * looking at the one part that worked.
 *
 * So the channels are ordered **database, broadcast, mail** — the two that
 * work today run first, and the slowest and least reliable runs last, with
 * the bell row already written when it does — and the whole send is wrapped
 * once, here, rather than at each of the seven call sites. A guard per caller
 * is how one caller ends up without one.
 *
 * ## Whether there is a mailer at all is asked here too
 *
 * `mail` is added to a notification's channels only when this says there is
 * somewhere to send it, because Laravel's mail manager throws on a transport
 * it cannot build and a missing `MAIL_MAILER` would otherwise turn every
 * share into a logged warning. An installation that has configured nothing
 * behaves exactly as it did before this existed.
 *
 * `delivers()` is the narrower question and a different one: the `log` and
 * `array` transports are configured, cannot fail, and deliver to nobody. That
 * is a legitimate development setting rather than a fault, so it is not
 * treated as missing — but a screen promising an administrator that mail goes
 * out would be lying, which is why the account page and `setup:doctor` ask
 * this one.
 */
final class Notifier
{
    /** Transports that accept a message and deliver it to no one. */
    private const INERT = ['log', 'array'];

    /**
     * Send a notification; log and carry on if it cannot be delivered.
     *
     * @param  mixed  $notifiables  one notifiable, or a collection of them
     */
    public static function send(mixed $notifiables, Notification $notification): void
    {
        try {
            Notifications::send($notifiables, $notification);
        } catch (Throwable $exception) {
            Log::warning('A notification could not be sent.', [
                'notification' => $notification::class,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * The channels a user-facing notification goes out on.
     *
     * One statement of the rule, used by every notification that has an email
     * form, so a fifth one added later cannot quietly disagree about who gets
     * an email.
     *
     * @return list<string>
     */
    public static function channelsFor(object $notifiable): array
    {
        $channels = ['database', 'broadcast'];

        if ($notifiable instanceof User && $notifiable->wantsEmail() && self::isConfigured()) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /** Is there a mailer this application could hand a message to? */
    public static function isConfigured(): bool
    {
        $mailer = config('mail.default');

        if (! is_string($mailer) || $mailer === '') {
            return false;
        }

        $transport = config('mail.mailers.'.$mailer.'.transport');

        if (! is_string($transport) || $transport === '') {
            return false;
        }

        // An SMTP mailer with no host is a half-filled `.env`, which throws at
        // send time rather than at boot.
        if ($transport === 'smtp' && blank(config('mail.mailers.'.$mailer.'.host'))) {
            return false;
        }

        return filled(config('mail.from.address'));
    }

    /** Would a message actually reach somebody, or only the log? */
    public static function delivers(): bool
    {
        if (! self::isConfigured()) {
            return false;
        }

        return ! in_array(config('mail.mailers.'.config('mail.default').'.transport'), self::INERT, true);
    }
}
