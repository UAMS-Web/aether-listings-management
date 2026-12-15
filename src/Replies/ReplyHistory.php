<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Replies;

use DateTimeImmutable;
use Illuminate\Support\Facades\Date;
use Statamic\Facades\Addon;
use Throwable;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReplyHistoryRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Models\ReviewVersionRecord;
use UAMSWeb\Aether\People\ListingsManagement\Storage\Timestamps;

/**
 * The audit of replies: one row for each step a reply takes, with the text at that moment. Rows are
 * only ever added, hold nothing a reviewer wrote, and stay when the review is deleted. They are kept
 * until someone sets how long to keep them. Each row names the entries its review belonged to, which
 * decides who may read it once the review is gone.
 */
final class ReplyHistory
{
    /** Google took the reply and rejected it. */
    public const string REJECTED = 'rejected';

    /** A submitted or approved reply was sent back to draft. */
    public const string RETURNED = 'returned';

    /** The reply was deleted from Google. */
    public const string DELETED = 'deleted';

    /** A later change replaced this one before it was sent. */
    public const string SUPERSEDED = 'superseded';

    /** The change was not sent: the sender, the review or the approval no longer allowed it. */
    public const string CANCELED = 'canceled';

    /** Google did not take the change, or could not be reached to say. */
    public const string FAILED = 'failed';

    /** A read of Google found the reply's text changed there, outside the add-on. */
    public const string CHANGED = 'changed';

    /** The review's last stored copy reached the retention limit and was deleted here. Google may still show it. */
    public const string EXPIRED = 'expired';

    /** Google said the review no longer exists, so it was deleted here. */
    public const string REMOVED = 'removed';

    /** Whether the rows name their review's entries, once asked. */
    private ?bool $locates = null;

    /**
     * Add a row. It takes the entries of the review's latest stored version, or of its last row where
     * none is stored, so the row is shown to those the review was shown to.
     *
     * @param  ?string  $comment  The reply's text, null where none is held.
     * @param  ?string  $from  The state before, null where there was no reply.
     * @param  ?string  $by  The user, null where no user asked.
     * @param  ?int  $version  The saved reply's version, null where none is saved.
     */
    public function record(string $location, string $reviewId, ?string $comment, ?string $from, string $to, ?string $by, ?int $version = null): void
    {
        $row = [
            'location' => $location,
            'review_id' => $reviewId,
            'comment' => $comment,
            'from_state' => $from,
            'to_state' => $to,
            'changed_by' => $by,
            'version' => $version,
            'changed_at' => Timestamps::column(DateTimeImmutable::createFromInterface(Date::now())),
        ];

        // A site that has not migrated for the entries still records, and the purge that records as it goes still runs
        if ($this->locates()) {
            [$row['location_entry_id'], $row['provider_entry_id']] = $this->entries($location, $reviewId);
        }

        ReplyHistoryRecord::query()->create($row);
    }

    /**
     * Whether the rows name their review's entries, which they do not until the site has migrated.
     */
    public function locates(): bool
    {
        if ($this->locates === null) {
            $record = new ReplyHistoryRecord;
            $this->locates = $record->getConnection()->getSchemaBuilder()->hasColumn($record->getTable(), 'location_entry_id');
        }

        return $this->locates;
    }

    /**
     * Whether a review's reply has taken any step.
     */
    public function has(string $location, string $reviewId): bool
    {
        return $this->kept() && ReplyHistoryRecord::query()->where(['location' => $location, 'review_id' => $reviewId])->exists();
    }

    /**
     * The location and provider entries a row about this review is shown by.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function entries(string $location, string $reviewId): array
    {
        $where = ['location' => $location, 'review_id' => $reviewId];
        $from = ReviewVersionRecord::query()->where($where)->orderByDesc('review_updated_at')->orderByDesc('review_updated_nanos')->first()
            ?? ReplyHistoryRecord::query()->where($where)->orderByDesc('id')->first();
        $entry = static fn (string $column): ?string => Values::str($from?->getAttribute($column)) ?: null;

        return [$entry('location_entry_id'), $entry('provider_entry_id')];
    }

    /**
     * Add a row for what became of a change asked of Google. A row that cannot be written is reported,
     * not thrown: what happened at Google stands whatever happens here.
     */
    public function recordSent(string $location, string $reviewId, ?string $comment, ?string $from, string $to, ?string $by, ?int $version = null): void
    {
        try {
            $this->record($location, $reviewId, $comment, $from, $to, $by, $version);
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    /**
     * The steps of one review's reply, oldest first.
     *
     * @return list<array{comment: ?string, from: ?string, to: string, by: ?string, at: string, version: ?int}>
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
                'version' => is_numeric($row['version'] ?? null) ? (int) $row['version'] : null,
            ];
        }

        return $rows;
    }

    /**
     * The newest step of one review's reply, or null where it has none.
     *
     * @return ?array{comment: ?string, to: string, at: DateTimeImmutable}
     */
    public function last(string $location, string $reviewId): ?array
    {
        $row = ReplyHistoryRecord::query()->where(['location' => $location, 'review_id' => $reviewId])->orderByDesc('id')->first()?->getAttributes();

        return $row === null ? null : [
            'comment' => ($row['comment'] ?? null) === null ? null : Values::str($row['comment']),
            'to' => Values::str($row['to_state'] ?? null),
            'at' => Timestamps::parse($row['changed_at'] ?? null),
        ];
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
