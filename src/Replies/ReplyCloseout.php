<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

use Illuminate\Database\QueryException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReplyDraftRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReplyHistoryRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewAssignmentRecord;

/**
 * What becomes of the work on a review's reply when the review is deleted here, because it expired or
 * Google removed it.
 *
 * The unsent reply and the assignments leave the queues, and the history, which outlives the review,
 * records why. No retry queued before then is sent, even where the review is stored again by the time it
 * runs. A reply Google already holds is not touched: it is Google's to keep or remove.
 *
 * Run inside the transaction that deletes the review, so the work and the review go together. The note
 * that stops a waiting retry is written once that transaction commits, so a deletion rolled back stops
 * nothing. A history row that cannot be written is reported and does not stop the deletion: the limit on
 * how long Google's data is kept comes first.
 */
final readonly class ReplyCloseout
{
    public function __construct(
        private ReplyHistory $history = new ReplyHistory,
        private ReplyRequests $requests = new ReplyRequests,
        private ReplyApproval $approval = new ReplyApproval,
    ) {}

    /**
     * Close out the reply of a review whose stored versions are about to be deleted. Called while its
     * newest version is still stored, so the row recorded takes the review's entries.
     *
     * @param  string  $location  The location resource name.
     * @param  string  $reviewId  Google's id for the review.
     * @param  string  $reason  `ReplyHistory::EXPIRED` or `ReplyHistory::REMOVED`.
     */
    public function close(string $location, string $reviewId, string $reason): void
    {
        $where = ['location' => $location, 'review_id' => $reviewId];
        $drafts = ReplyDraftRecord::kept();
        $draft = $drafts ? $this->approval->find($location, $reviewId) : null;
        $open = $draft instanceof ReplyDraft && $draft->state !== ReplyState::Posted ? $draft : null;
        $assignments = ReviewAssignmentRecord::kept();
        $assignment = $assignments ? ReviewAssignmentRecord::query()->where($where)->first() : null;
        $assigned = Values::str($assignment?->getAttribute('assignee')) !== '' || Values::str($assignment?->getAttribute('approver')) !== '';

        // Unsent work says why it stopped, and a reply with steps on record says where they ended
        if ($this->history->kept() && ($open instanceof ReplyDraft || $assigned || $this->history->has($location, $reviewId))) {
            $connection = new ReplyHistoryRecord()->getConnection();

            try {
                // A savepoint of its own, so a refused row leaves the deletion's transaction usable
                $connection->transaction(fn () => $this->history->record($location, $reviewId, $open?->comment, $open?->state->value, $reason, null, $open?->version));
            } catch (QueryException $queryException) {
                report($queryException);
            }
        }

        if ($drafts) {
            ReplyDraftRecord::query()->where($where)->delete();
        }

        if ($assignments) {
            ReviewAssignmentRecord::query()->where($where)->delete();
        }

        new ReplyHistoryRecord()->getConnection()->afterCommit(fn () => $this->requests->close($location, $reviewId, $reason));
    }
}
