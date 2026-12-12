<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Storage;

/**
 * The one-way name of a stored copy, kept after the purge so the same copy is
 * not stored again. It holds nothing Google returned in readable form.
 */
final class CopyHash
{
    /**
     * The name of one version of a review, told apart by when its author last changed it.
     *
     * @param  StoredReview  $review  The review version.
     */
    public static function review(StoredReview $review): string
    {
        return self::of(['review', $review->location, $review->reviewId, Timestamps::text($review->updatedAt)]);
    }

    /**
     * The name of one metric value's place: its location, metric and day.
     *
     * @param  DailyMetric  $metric  The metric row.
     */
    public static function metric(DailyMetric $metric): string
    {
        return self::metricAt($metric->location, $metric->metric, $metric->date);
    }

    /**
     * The name of a metric value's place, which does not depend on the value.
     *
     * @param  string  $location  The location resource name.
     * @param  string  $metric  Google's metric name.
     * @param  string  $date  The day measured, `YYYY-MM-DD`.
     */
    public static function metricAt(string $location, string $metric, string $date): string
    {
        return self::of(['metric', $location, $metric, $date]);
    }

    /**
     * The name of a listing's day, which Google answered for every metric.
     *
     * @param  string  $listing  The listing resource name.
     * @param  string  $date  The day measured, `YYYY-MM-DD`.
     */
    public static function coverage(string $listing, string $date): string
    {
        return self::of(['coverage', $listing, $date]);
    }

    /**
     * Hash a list of parts so that no two lists share a name.
     *
     * @param  list<string>  $parts  The parts that identify the copy.
     */
    private static function of(array $parts): string
    {
        return hash('sha256', serialize($parts));
    }
}
