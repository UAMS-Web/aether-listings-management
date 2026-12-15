<?php

declare(strict_types=1);

use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\RateLimitedException;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ReadBudget;

/**
 * The pace and backoff of an API's reads.
 *
 * @command  vendor/bin/pest tests/Unit/BusinessProfile/ReadBudgetTest.php
 */

/**
 * A budget on a clock that only its own pauses move.
 *
 * @param  list<int>  $waits  Receives each pause.
 */
function pacedBudget(int $perMinute, int &$now, array &$waits): ReadBudget
{
    return new ReadBudget($perMinute, function () use (&$now): int {
        return $now;
    }, function (int $seconds) use (&$now, &$waits): void {
        $waits[] = $seconds;
        $now += $seconds;
    });
}

it('waits for the oldest read to age out of a full minute, and not before it is full', function (): void {
    $now = 1000;
    $waits = [];
    $budget = pacedBudget(2, $now, $waits);
    $read = fn (): array => $budget->read(fn (): array => []);

    $read();
    $now += 10;
    $read();
    expect($waits)->toBe([]);

    $now += 5;
    $read();
    expect($waits)->toBe([45]);

    // The second read, sent at 1010, is now the oldest
    $read();
    expect($waits)->toBe([45, 10]);

    // And the one sent after that last wait was stamped when it went, at 1070
    $read();
    expect($waits)->toBe([45, 10, 50]);
});

it('counts each retry against the minute', function (): void {
    $now = 1000;
    $waits = [];
    $tries = 0;

    pacedBudget(1, $now, $waits)->read(function () use (&$tries): array {
        return ++$tries === 1 ? throw new RateLimitedException('slow down') : [];
    });

    // The pause after the refusal, then the rest of the minute the first try holds
    expect($waits)->toBe([5, 55]);
});

it('still finds the oldest read after an earlier one has aged out', function (): void {
    $now = 1000;
    $waits = [];
    $budget = pacedBudget(2, $now, $waits);
    $read = fn (): array => $budget->read(fn (): array => []);

    $read();
    $now += 30;
    $read();
    $now += 35;
    $read();
    $read();

    // The read at 1030 holds the minute until 1090
    expect($waits)->toBe([25]);
});

it('forgets a read exactly a minute old', function (): void {
    $now = 1000;
    $waits = [];
    $budget = pacedBudget(1, $now, $waits);

    $budget->read(fn (): array => []);
    $now += 60;
    $budget->read(fn (): array => []);

    expect($waits)->toBe([]);
});

it('sends at least one read a minute whatever it is given', function (): void {
    $now = 1000;
    $waits = [];

    pacedBudget(0, $now, $waits)->read(fn (): array => []);

    expect($waits)->toBe([]);
});

it('retries a refused read after each pause, then gives the refusal up', function (): void {
    $now = 1000;
    $waits = [];
    $tries = 0;

    expect(function () use (&$now, &$waits, &$tries): void {
        pacedBudget(100, $now, $waits)->read(function () use (&$tries): never {
            $tries++;

            throw new RateLimitedException('try '.$tries);
        });
    })->toThrow(RateLimitedException::class, 'try 4')
        ->and($waits)->toBe([5, 15, 40]);
});

it('returns the reply of a retry that goes through', function (): void {
    $now = 1000;
    $waits = [];
    $tries = 0;

    $reply = pacedBudget(100, $now, $waits)->read(function () use (&$tries): array {
        return ++$tries < 3 ? throw new RateLimitedException('slow down') : ['ok' => true];
    });

    expect($reply)->toBe(['ok' => true])->and($waits)->toBe([5, 15]);
});

it('does not retry a refusal for the whole day', function (): void {
    $now = 1000;
    $waits = [];

    expect(function () use (&$now, &$waits): void {
        pacedBudget(100, $now, $waits)->read(fn (): never => throw new RateLimitedException('per day', true));
    })->toThrow(RateLimitedException::class, 'per day')
        ->and($waits)->toBe([]);
});

it('keeps 300 reads a minute by default, on the system clock', function (): void {
    $waits = [];
    $budget = new ReadBudget(wait: function (int $seconds) use (&$waits): void {
        $waits[] = $seconds;
    });

    for ($sent = 0; $sent < 300; $sent++) {
        $budget->read(fn (): array => []);
    }

    expect($waits)->toBe([]);
    $budget->read(fn (): array => []);
    expect($waits)->toHaveCount(1)
        ->and($waits[0])->toBeGreaterThan(0)->toBeLessThanOrEqual(60);
});

it('sleeps for real when given no way to wait', function (): void {
    $before = microtime(true);

    // A read one second short of a minute old leaves a one second wait
    $clock = [1000, 1059, 1060];
    $budget = new ReadBudget(1, function () use (&$clock): int {
        return (int) array_shift($clock);
    });
    $budget->read(fn (): array => []);
    $budget->read(fn (): array => []);

    expect(microtime(true) - $before)->toBeGreaterThanOrEqual(0.9);
});

it('stops retrying once the next pause would pass the most it may wait', function (int $maxWait, array $paused, int $tries): void {
    $now = 1000;
    $waits = [];
    $sent = 0;

    expect(function () use (&$now, &$waits, &$sent, $maxWait): void {
        pacedBudget(100, $now, $waits)->read(function () use (&$sent): never {
            $sent++;

            throw new RateLimitedException('slow down');
        }, $maxWait);
    })->toThrow(RateLimitedException::class, 'slow down')
        ->and($waits)->toBe($paused)
        ->and($sent)->toBe($tries);
})->with([
    'none left for the first pause' => [4, [], 1],
    'room for the first pause only' => [10, [5], 2],
    'room for the first two' => [20, [5, 15], 3],
    'exactly the first pause' => [5, [5], 2],
]);

it('waits as long as it must when no most is given', function (): void {
    $now = 1000;
    $waits = [];

    expect(function () use (&$now, &$waits): array {
        return pacedBudget(100, $now, $waits)->read(fn (): never => throw new RateLimitedException('slow down'));
    })->toThrow(RateLimitedException::class)
        ->and($waits)->toBe(ReadBudget::BACKOFF);
});

it('refuses without sending when the pace would wait past the most it may', function (): void {
    $now = 1000;
    $waits = [];
    $budget = pacedBudget(1, $now, $waits);
    $sent = 0;
    $read = function (?int $maxWait) use ($budget, &$sent): array {
        return $budget->read(function () use (&$sent): array {
            $sent++;

            return [];
        }, $maxWait);
    };

    $read(null);
    $now += 20;

    // The oldest read ages out in 40 seconds
    expect(fn (): array => $read(39))->toThrow(RateLimitedException::class, "The read waits 40 seconds for the minute's reads to age out, more than the 39 allowed.")
        ->and($waits)->toBe([])
        ->and($sent)->toBe(1);

    try {
        $read(39);
    } catch (RateLimitedException $rateLimitedException) {
        expect($rateLimitedException->refused)->toBeFalse()
            ->and($rateLimitedException->daily)->toBeFalse();
    }

    // Exactly the wait is allowed, and what it waits counts against the retries after it
    expect($read(40))->toBe([])
        ->and($waits)->toBe([40])
        ->and($sent)->toBe(2);
});

it('counts the pace wait against the pauses before a retry', function (): void {
    $now = 1000;
    $waits = [];
    $budget = pacedBudget(1, $now, $waits);
    $budget->read(fn (): array => []);
    $now += 50;
    $tries = 0;

    // 10 seconds to wait for the pace, then a first pause of 5 that no longer fits in 12
    expect(function () use ($budget, &$tries): array {
        return $budget->read(function () use (&$tries): never {
            $tries++;

            throw new RateLimitedException('slow down');
        }, 12);
    })->toThrow(RateLimitedException::class, 'slow down')
        ->and($waits)->toBe([10])
        ->and($tries)->toBe(1);
});

it('takes what the pauses before it spent out of what the pace may wait', function (): void {
    $now = 1000;
    $waits = [];
    $tries = 0;
    $budget = pacedBudget(1, $now, $waits);

    // The first try is refused and paused 5 seconds, so the retry waits 55 more for the minute, past the 53 left of 58
    expect(function () use ($budget, &$tries): array {
        return $budget->read(function () use (&$tries): array {
            return ++$tries === 1 ? throw new RateLimitedException('slow down') : [];
        }, 58);
    })->toThrow(RateLimitedException::class, 'The read waits 55 seconds')
        ->and($waits)->toBe([5])
        ->and($tries)->toBe(1);
});
