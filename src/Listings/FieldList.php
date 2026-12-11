<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

use Illuminate\Contracts\Database\Query\Builder as DatabaseBuilder;
use Illuminate\Support\Collection;
use Statamic\Contracts\Query\Builder as StatamicBuilder;

/**
 * Turns a field value (a collection, a lazy relationship query or an array) into a flat list.
 */
final class FieldList
{
    /**
     * The value as a flat list, with each query builder replaced by its results.
     * Null, `false` and the empty string are an empty list.
     *
     * @param  mixed  $value  A collection, a query builder, an array or a scalar.
     * @return list<mixed>
     */
    public static function of(mixed $value): array
    {
        if (in_array($value, [null, false, ''], true)) {
            return [];
        }

        if ($value instanceof Collection) {
            $value = $value->all();
        }

        $items = [];

        foreach (is_array($value) ? $value : [$value] as $item) {
            array_push($items, ...self::expand($item));
        }

        return $items;
    }

    /**
     * A query builder's results, or the item itself.
     *
     * @param  mixed  $item  One item.
     * @return list<mixed>
     */
    private static function expand(mixed $item): array
    {
        return $item instanceof StatamicBuilder || $item instanceof DatabaseBuilder ? self::results($item) : [$item];
    }

    /**
     * What a query builder returns. Statamic's contract leaves out get(), which
     * every builder has, so it is looked for when called.
     *
     * @param  object  $builder  A Statamic or Laravel query builder.
     * @return list<mixed>
     */
    private static function results(object $builder): array
    {
        if (! method_exists($builder, 'get')) {
            return [];
        }

        $results = $builder->get();

        // The caller spreads these into a list of its own, whatever their keys
        // @pest-mutate-ignore: UnwrapArrayValues
        return $results instanceof Collection ? array_values($results->all()) : [];
    }
}
