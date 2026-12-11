<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Import\ImportReviews;
use UAMSWeb\Aether\People\ListingsManagement\Performance\SyncMetrics;

/**
 * The review import and metrics jobs carry their queue limits in the payload, as properties,
 * so that a worker on Laravel 12 applies them as one on Laravel 13 does.
 *
 * @command  vendor/bin/pest tests/Integration/Sync/QueuedJobLimitsTest.php
 */
covers(ImportReviews::class, SyncMetrics::class);

beforeEach(function (): void {
    Schema::create('jobs', static function (Blueprint $table): void {
        $table->id();
        $table->string('queue');
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
});

it('is queued with the limits a run needs, for any worker', function (string $class): void {
    // As the queue stores it, which is what a worker reads
    Queue::connection('database')->push(new $class);
    $payload = json_decode(Values::str(DB::table('jobs')->latest('id')->value('payload')), true, flags: JSON_THROW_ON_ERROR);

    expect(Arr::only(Values::arr($payload), ['maxTries', 'maxExceptions', 'timeout', 'backoff']))
        ->toEqual(['maxTries' => 0, 'maxExceptions' => 5, 'timeout' => 300, 'backoff' => '60']);
})->with([
    'the review import' => [ImportReviews::class],
    'the metrics run' => [SyncMetrics::class],
]);
