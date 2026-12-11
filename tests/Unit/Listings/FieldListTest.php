<?php

declare(strict_types=1);

use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Statamic\Contracts\Query\Builder as StatamicBuilder;
use Statamic\Stache\Query\EntryQueryBuilder;
use UAMSWeb\Aether\People\ListingsManagement\Listings\FieldList;

it('reads an empty value as no items', function (mixed $value): void {
    expect(FieldList::of($value))->toBe([]);
})->with([[null], [false], [''], [[]]]);

it('reads one value, an array and a collection as a list', function (): void {
    expect(FieldList::of('a'))->toBe(['a'])
        ->and(FieldList::of(0))->toBe([0])
        ->and(FieldList::of(['x' => 'a', 'y' => 'b']))->toBe(['a', 'b'])
        ->and(FieldList::of(new Collection(['x' => 'a', 'y' => 'b'])))->toBe(['a', 'b']);
});

it('replaces a query builder with its results', function (string $contract): void {
    $builder = Mockery::mock($contract);
    $builder->shouldReceive('get')->andReturn(new Collection([3 => 'b', 4 => 'c']));

    expect(FieldList::of($builder))->toBe(['b', 'c'])
        ->and(FieldList::of(['a', $builder, 'd']))->toBe(['a', 'b', 'c', 'd'])
        ->and(FieldList::of(new Collection([$builder])))->toBe(['b', 'c']);
})->with([EntryQueryBuilder::class, QueryBuilder::class]);

it('reads a builder with nothing to get as no items', function (): void {
    $builder = Mockery::mock(StatamicBuilder::class);
    $other = Mockery::mock(EntryQueryBuilder::class);
    $other->shouldReceive('get')->andReturn('not a collection');

    expect(FieldList::of([$builder, $other]))->toBe([]);
});
