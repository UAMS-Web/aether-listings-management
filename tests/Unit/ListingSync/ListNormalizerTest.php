<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as DatabaseBuilder;
use Illuminate\Support\Collection;
use Statamic\Contracts\Query\Builder as StatamicBuilder;
use Statamic\Stache\Query\EntryQueryBuilder;
use UAMSWeb\Aether\People\ListingsManagement\ListingSync\ListNormalizer;

covers(ListNormalizer::class);

afterEach(function (): void {
    Mockery::close();
});

it('keeps single values and reindexes arrays and collections', function (): void {
    $normalizer = new ListNormalizer;
    $row = (object) ['code' => 'cardiology'];

    expect($normalizer->normalize(null))->toBe([])
        ->and($normalizer->normalize(false))->toBe([])
        ->and($normalizer->normalize(''))->toBe([])
        ->and($normalizer->normalize(true))->toBe([true])
        ->and($normalizer->normalize(0))->toBe([0])
        ->and($normalizer->normalize('cardiology'))->toBe(['cardiology'])
        ->and($normalizer->normalize($row))->toBe([$row])
        ->and($normalizer->normalize([4 => $row, 'clinic' => 'west']))->toBe([$row, 'west'])
        ->and($normalizer->normalize(new Collection(['clinic' => 'west', 4 => $row])))->toBe(['west', $row]);
});

it('expands saved relationship query results in place and ignores their keys', function (): void {
    $entry = (object) ['id' => 'east'];
    $statamic = Mockery::mock(EntryQueryBuilder::class);
    $statamic->shouldReceive('get')->twice()->andReturn(new Collection([12 => $entry]));
    $database = Mockery::mock(DatabaseBuilder::class);
    $database->shouldReceive('get')->once()->andReturn(new Collection([9 => 'south']));
    $eloquent = Mockery::mock(EloquentBuilder::class);
    $eloquent->shouldReceive('get')->once()->andReturn(new Collection([7 => 'north']));
    $normalizer = new ListNormalizer;

    expect($normalizer->normalize($statamic))->toBe([$entry])
        ->and($normalizer->normalize(new Collection(['west', $statamic, $database, $eloquent, 'central'])))->toBe([
            'west', $entry, 'south', 'north', 'central',
        ]);
});

it('recognizes a query contract that offers no results method', function (): void {
    $query = Mockery::mock(StatamicBuilder::class);

    expect((new ListNormalizer)->normalize($query))->toBe([]);
});

it('ignores a relationship whose builder has no usable result collection', function (): void {
    $query = Mockery::mock(EntryQueryBuilder::class);
    $query->shouldReceive('get')->once()->andReturn(null);

    expect((new ListNormalizer)->normalize(['west', $query, 'east']))->toBe(['west', 'east']);
});
