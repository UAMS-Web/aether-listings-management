<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Reviews;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;

/**
 * What the reviews list is narrowed to. A value that is not one of the choices is dropped.
 */
final readonly class ReviewFilters
{
    private const array REPLY = ['none', 'replied', 'pending', 'rejected'];

    private const array YES_NO = ['yes', 'no'];

    private const array QUEUE = ['mine', 'unassigned', 'approval'];

    /** The days a reply can be asked to have waited for approval. */
    private const array WAITING = ['1', '3', '7'];

    public function __construct(
        public ?string $location = null,
        public ?string $provider = null,
        public ?int $rating = null,
        public ?string $reply = null,
        public ?string $from = null,
        public ?string $to = null,
        public ?string $acknowledged = null,
        public ?string $needsReply = null,
        public ?string $queue = null,
        public ?string $waiting = null,
        public ?string $approver = null,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $text = static fn (string $key): ?string => Values::str($request->query($key)) ?: null;
        $one = static fn (string $key, array $choices): ?string => in_array($text($key), $choices, true) ? $text($key) : null;
        $rating = filter_var($request->query('rating'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);

        return new self(
            $text('location'),
            $text('provider'),
            is_int($rating) ? $rating : null,
            $one('reply', self::REPLY),
            self::day($text('from')),
            self::day($text('to')),
            $one('acknowledged', self::YES_NO),
            $one('needs_reply', self::YES_NO),
            $one('queue', self::QUEUE),
            $one('waiting', self::WAITING),
            // `me`, `unassigned` or a user's id
            $text('approver'),
        );
    }

    /**
     * The filters as the page holds them, with an empty string for one not set.
     *
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'location' => $this->location ?? '',
            'provider' => $this->provider ?? '',
            'rating' => (string) $this->rating,
            'reply' => $this->reply ?? '',
            'from' => $this->from ?? '',
            'to' => $this->to ?? '',
            'acknowledged' => $this->acknowledged ?? '',
            'needs_reply' => $this->needsReply ?? '',
            'queue' => $this->queue ?? '',
            'waiting' => $this->waiting ?? '',
            'approver' => $this->approver ?? '',
        ];
    }

    private static function day(?string $text): ?string
    {
        $day = $text === null ? false : DateTimeImmutable::createFromFormat('!Y-m-d', $text, new DateTimeZone('UTC'));

        // Read back, so that 2026-02-31 is refused rather than taken as 3 March
        return $day !== false && $day->format('Y-m-d') === $text ? $text : null;
    }
}
