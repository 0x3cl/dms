<?php

namespace App\Enums;

/**
 * What a notification in the header bell is *about*.
 *
 * The bell used to render one bell icon over every row, so a document shared
 * with you, somebody asking to open one of yours, and an answer to something
 * you asked for were three different events reading as one list of sentences.
 * A reader with nine of them had to read all nine to find out whether any of
 * them needed an answer.
 *
 * It is an enum beside `DocumentAction` rather than an icon string written
 * into each notification, for the same reason that one is: the stored value is
 * a slug and the wording, the symbol and the colour are read off it, so a
 * correction to any of the three does not have to be applied to rows already
 * written. A notification is history — it says what happened and when — and
 * nothing may rewrite it.
 *
 * `tryFrom()` is how every reader gets at it, because the oldest rows predate
 * the key entirely: a notification written before this existed has no kind,
 * which is a gap rather than an error, and the bell falls back to a plain
 * bell. Inventing one by parsing the sentence would be a guess recorded as a
 * fact.
 */
enum NotificationKind: string
{
    /** A restricted document was shared with you — by upload, or by an edit. */
    case Shared = 'shared';

    /** Somebody is asking to open a document you uploaded. */
    case AccessRequested = 'access_requested';

    /** Something you asked for was granted, or was not. */
    case AccessGranted = 'access_granted';
    case AccessDeclined = 'access_declined';

    /*
     * A backup finished, or did not — and the same pair again for its off-site
     * copy, which is a separate event with a separate failure.
     *
     * These are in the bell rather than on the Backups page alone because the
     * person who asked for a backup has walked away from that page by the time
     * it finishes, and the one who did not ask for it — a scheduled run that
     * failed at two in the morning — is never on it. A backup that silently did
     * not happen is the only kind of failure this module can have that nobody
     * notices until it matters.
     *
     * Only an administrator holding `backups.read` ever receives one; see
     * App\Jobs\Concerns\AnnouncesBackupRun::recipients().
     */
    case BackupReady = 'backup_ready';
    case BackupFailed = 'backup_failed';
    case BackupCopied = 'backup_copied';
    case BackupCopyFailed = 'backup_copy_failed';

    /**
     * Documents tagged on you that you have not acknowledged.
     *
     * Amber, and the only kind in this enum written by a **scheduled**
     * command rather than by somebody's action — which is exactly why it
     * exists: the dashboard has had a "Not acknowledged" card from the start
     * and nothing ever chased it, so a queue nobody is reminded of is a list.
     */
    case Awaiting = 'awaiting';

    /** The short word the bell puts above the sentence. */
    public function label(): string
    {
        return match ($this) {
            self::Shared => 'Shared with you',
            self::AccessRequested => 'Access requested',
            self::AccessGranted => 'Access granted',
            self::AccessDeclined => 'Access declined',
            self::BackupReady => 'Backup ready',
            self::BackupFailed => 'Backup failed',
            self::BackupCopied => 'Copied off-site',
            self::BackupCopyFailed => 'Off-site copy failed',
            self::Awaiting => 'Waiting on you',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Shared => 'fa-solid fa-share-from-square',
            self::AccessRequested => 'fa-solid fa-user-clock',
            self::AccessGranted => 'fa-solid fa-lock-open',
            self::AccessDeclined => 'fa-solid fa-circle-xmark',
            self::BackupReady => 'fa-solid fa-shield-halved',
            self::BackupFailed => 'fa-solid fa-triangle-exclamation',
            self::BackupCopied => 'fa-brands fa-google-drive',
            self::BackupCopyFailed => 'fa-solid fa-cloud-arrow-up',
            self::Awaiting => 'fa-solid fa-hourglass-half',
        };
    }

    /**
     * The colour of the badge on the face, grouped by what the row *means*
     * rather than one shade each — the same rule `DocumentAction::tone()`
     * follows. Something arriving for you is blue, something waiting on you is
     * amber, a yes is green and a no is rose.
     *
     * Tailwind utilities rather than a token, because the bell renders them
     * directly, and with no `dark:` variants: the dark theme remaps these same
     * utilities under `html.dark`.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Shared => 'bg-sky-100 text-[#07559e]',
            self::AccessRequested => 'bg-amber-100 text-amber-600',
            // Waiting on you, which is what amber means here.
            self::Awaiting => 'bg-amber-100 text-amber-600',
            self::AccessGranted => 'bg-emerald-100 text-emerald-600',
            self::AccessDeclined => 'bg-rose-100 text-rose-600',
            /*
             * A finished backup is a yes, so it is green, and a copy reaching
             * the off-site account is something arriving rather than something
             * completing — blue, like a document arriving for you. Both failures
             * are rose, which is the one place these four part company with the
             * "waiting on you" reading of amber: a failed backup is not waiting
             * on anybody, it is a no.
             */
            self::BackupReady => 'bg-emerald-100 text-emerald-600',
            self::BackupCopied => 'bg-sky-100 text-[#07559e]',
            self::BackupFailed, self::BackupCopyFailed => 'bg-rose-100 text-rose-600',
        };
    }
}
