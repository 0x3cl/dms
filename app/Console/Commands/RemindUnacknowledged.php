<?php

namespace App\Console\Commands;

use App\Models\Document;
use App\Models\User;
use App\Notifications\DocumentsAwaitingYou;
use App\Support\Notifier;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Chase what nobody else can clear.
 *
 * A document tagged on somebody is a hand-off, and the trail only records
 * that it landed when the person says so. Nothing else can say it for them —
 * which is why `Received` is `postable()` and `Downloaded` never will be —
 * so an unacknowledged document stays unacknowledged until somebody is
 * asked.
 *
 * Four rules, and each is a refusal rather than a tuning knob.
 *
 * **Nothing is chased on the day it arrives.** `--days` is a floor, three by
 * default, because a reminder that overtakes the notification it is
 * reminding about is noise with a worse name on it.
 *
 * **Nobody is chased twice in a window.** `document_recipients.reminded_at`
 * is stamped per person per document, and the same window applies to it —
 * so a document somebody has decided not to acknowledge yet does not arrive
 * every Monday until they give in. The inevitable end of that is a mail rule
 * filing this application away unread, which costs the office the one
 * channel that reaches somebody who is not in the app.
 *
 * **One notification per person**, holding every document waiting on them,
 * for the same reason.
 *
 * **It is a dry run unless told otherwise**, like every other command here
 * that reaches other people — these ones reach their attention rather than
 * their bytes, which is a smaller cost and the same rule.
 */
class RemindUnacknowledged extends Command
{
    protected $signature = 'documents:remind
        {--days=3 : Only documents tagged at least this many days ago}
        {--apply : Actually send; without it, report only}';

    protected $description = 'Remind people about documents tagged on them that they have not acknowledged';

    public function handle(): int
    {
        $days = max(0, (int) $this->option('days'));
        $apply = (bool) $this->option('apply');
        $cutoff = Carbon::now()->subDays($days);

        /*
         * Tagged, still tagged, old enough, and not chased inside the same
         * window — in SQL, because the alternative is reading every tagging
         * the office has ever made into memory to filter four booleans.
         *
         * `delivered` is a `whereNotExists` rather than a join: a person may
         * have acknowledged the same document twice, which is deliberately
         * allowed, and a join would then hand this row back twice.
         */
        $rows = DB::table('document_recipients')
            ->join('documents', 'documents.id', '=', 'document_recipients.document_id')
            ->whereNull('document_recipients.revoked_at')
            ->whereNull('documents.deleted_at')
            ->where('document_recipients.created_at', '<=', $cutoff)
            ->where(fn ($query) => $query
                ->whereNull('document_recipients.reminded_at')
                ->orWhere('document_recipients.reminded_at', '<=', $cutoff))
            ->whereNotExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('document_logs')
                ->whereColumn('document_logs.document_id', 'document_recipients.document_id')
                ->whereColumn('document_logs.actor_id', 'document_recipients.user_id')
                ->whereIn('document_logs.action', \App\Enums\DocumentAction::deliveryValues()))
            ->get(['document_recipients.user_id', 'document_recipients.document_id']);

        if ($rows->isEmpty()) {
            $this->info('Nothing is waiting on anybody.');

            return self::SUCCESS;
        }

        $byPerson = $rows->groupBy('user_id');
        $sent = 0;

        foreach ($byPerson as $userId => $theirs) {
            $user = User::find($userId);

            // A closed account cannot sign in, so there is nothing for it to
            // act on; its rows stay unreminded rather than being stamped,
            // because the stamp is a record of having asked somebody.
            if (! $user) {
                continue;
            }

            $documents = Document::query()
                ->whereIn('id', $theirs->pluck('document_id'))
                ->orderBy('created_at')
                ->get(['id', 'code', 'title', 'created_at']);

            if ($documents->isEmpty()) {
                continue;
            }

            $this->line(sprintf(
                '%-32s %d document%s%s',
                $user->name,
                $documents->count(),
                $documents->count() === 1 ? '' : 's',
                $user->wantsEmail() ? '' : '  (bell only)',
            ));

            if (! $apply) {
                continue;
            }

            Notifier::send($user, new DocumentsAwaitingYou($documents));

            /*
             * Stamped after the send, and for every document in the batch.
             * Stamping first would mean a failure here is silently never
             * retried; stamping only the ones named in the email would chase
             * the rest again next week as if they were new.
             */
            DB::table('document_recipients')
                ->where('user_id', $user->id)
                ->whereIn('document_id', $documents->pluck('id'))
                ->update(['reminded_at' => now()]);

            $sent++;
        }

        $this->newLine();

        $this->info($apply
            ? $sent.' '.($sent === 1 ? 'person was' : 'people were').' reminded.'
            : 'Dry run — nothing was sent. Pass --apply to send.');

        return self::SUCCESS;
    }
}
