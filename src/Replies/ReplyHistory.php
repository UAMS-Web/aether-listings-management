<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

use DateTimeImmutable;
use Illuminate\Support\Facades\Date;
use Statamic\Facades\Addon;
use Throwable;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReplyHistoryRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Timestamps;

/**
 * The audit of replies: one row for each step a reply takes, with the text at that moment. Rows are
 * only ever added, hold nothing a reviewer wrote, and stay when the review is deleted. They are kept
 * until someone sets how long to keep them.
 */
final class ReplyHistory
{
    /** Google took the reply and rejected it. */
    public const string REJECTED = 'rejected';

    /** A submitted or approved reply was sent back to draft. */
    public const string RETURNED = 'returned';

    /** The reply was deleted from Google. */
    public const string DELETED = 'deleted';

    /**
     * Add a row.
     *
     * @param  ?string  $comment  The reply's text, null where none is held.
     * @param  ?string  $from  The state before, null where there was no reply.
     * @param  ?string  $by  The user, null where no user asked.
     */
    public function record(string $location, string $reviewId, ?string $comment, ?string $from, string $to, ?string $by): void
    {
        ReplyHistoryRecord::query()->create([
            'location' => $location,
            'review_id' => $reviewId,
            'comment' => $comment,
            'from_state' => $from,
            'to_state' => $to,
            'changed_by' => $by,
            'changed_at' => Timestamps::column(DateTimeImmutable::createFromInterface(Date::now())),
        ]);
    }

    /**
     * Add a row for a change Google has already made. A row that cannot be written is reported, not
     * thrown: the change stands whatever happens here.
     */
    public function recordSent(string $location, string $reviewId, ?string $comment, ?string $from, string $to, ?string $by): void
    {
        try {
            $this->record($location, $reviewId, $comment, $from, $to, $by);
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    /**
     * The steps of one review's reply, oldest first.
     *
     * @return list<array{comment: ?string, from: ?string, to: string, by: ?string, at: string}>
     */
    public function of(string $location, string $reviewId): array
    {
        if (! $this->kept()) {
            return [];
        }

        $text = static fn (mixed $value): ?string => $value === null ? null : Values::str($value);
        $rows = [];

        foreach (ReplyHistoryRecord::query()->where(['location' => $location, 'review_id' => $reviewId])->orderBy('id')->get() as $record) {
            $row = $record->getAttributes();

            $rows[] = [
                'comment' => $text($row['comment'] ?? null),
                'from' => $text($row['from_state'] ?? null),
                'to' => Values::str($row['to_state'] ?? null),
                'by' => $text($row['changed_by'] ?? null),
                'at' => Values::str($row['changed_at'] ?? null),
            ];
        }

        return $rows;
    }

    /**
     * The days a row is kept, or null to keep it for good. Anything but a whole number of at least 1
     * keeps it, so a bad value never deletes the audit.
     */
    public function days(): ?int
    {
        $settings = Addon::get('uams-web/aether-listings-management')->settings()->raw();
        $days = filter_var($settings['reply_history_days'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($days) ? $days : null;
    }

    /**
     * Whether the table is there, which it is not until the site has migrated.
     */
    public function kept(): bool
    {
        $record = new ReplyHistoryRecord;

        return $record->getConnection()->getSchemaBuilder()->hasTable($record->getTable());
    }

    /**
     * Delete the rows older than the days set, and answer how many.
     */
    public function purge(DateTimeImmutable $now): int
    {
        $days = $this->days();

        if ($days === null || ! $this->kept()) {
            return 0;
        }

        $old = ReplyHistoryRecord::query()->where('changed_at', '<=', Timestamps::cutoff($now, $days));
        $count = $old->count();
        $old->delete();

        return $count;
    }
}
