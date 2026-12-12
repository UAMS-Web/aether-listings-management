<?php

declare(strict_types=1);

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ListingIndex;

/**
 * The listings by store code, and what counts as the same listing twice.
 *
 * @command  vendor/bin/pest tests/Unit/BusinessProfile/ListingIndexTest.php
 */
covers(ListingIndex::class);

it('holds a listing once when the same location in the same account is delivered again', function (): void {
    $index = new ListingIndex([
        ['account' => 'accounts/1', 'listing' => ['name' => 'locations/7', 'storeCode' => 'west']],
        ['account' => 'accounts/1', 'listing' => ['name' => 'locations/7', 'storeCode' => 'west']],
    ]);

    expect($index->find('west'))->toHaveCount(1);
});

it('keeps two different locations that share a store code', function (): void {
    $index = new ListingIndex([
        ['account' => 'accounts/1', 'listing' => ['name' => 'locations/7', 'storeCode' => 'west']],
        ['account' => 'accounts/1', 'listing' => ['name' => 'locations/8', 'storeCode' => 'west']],
    ]);

    expect(array_column(array_column($index->find('west'), 'listing'), 'name'))->toBe(['locations/7', 'locations/8']);
});

it('keeps a location name found in another account as a separate listing', function (): void {
    $index = new ListingIndex([
        ['account' => 'accounts/1', 'listing' => ['name' => 'locations/7', 'storeCode' => 'west']],
        ['account' => 'accounts/2', 'listing' => ['name' => 'locations/7', 'storeCode' => 'west']],
    ]);

    expect(array_column($index->find('west'), 'account'))->toBe(['accounts/1', 'accounts/2']);
});

it('cannot tell nameless listings apart, so it keeps each one', function (): void {
    $index = new ListingIndex;
    $index->add('accounts/1', ['storeCode' => 'west']);
    $index->add('accounts/1', ['storeCode' => 'west']);
    $index->add('accounts/1', ['name' => '', 'storeCode' => 'east']);
    $index->add('accounts/1', ['name' => '', 'storeCode' => 'east']);

    expect($index->find('west'))->toHaveCount(2)
        ->and($index->find('east'))->toHaveCount(2);
});

it('leaves out a listing with no store code, and finds nothing for an unknown one', function (): void {
    $index = new ListingIndex;
    $index->add('accounts/1', ['name' => 'locations/7']);
    $index->add('accounts/1', ['name' => 'locations/8', 'storeCode' => 'east']);

    expect($index->find(''))->toBe([])
        ->and($index->find('west'))->toBe([])
        ->and($index->find('east'))->toHaveCount(1);
});
