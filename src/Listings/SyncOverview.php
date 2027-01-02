<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Listings;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Action;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuota;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\CreateQuotaStore;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Mode;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\ProductionCheck;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Silos;
use UAMSWeb\Aether\People\ListingsManagement\BusinessProfile\Values;
use UAMSWeb\Aether\People\ListingsManagement\Laravel\QueuedSyncJobs;

/**
 * What the sync is doing now, read from the queue, the create counter and the
 * activity log. Nothing here asks Google.
 */
final readonly class SyncOverview
{
    /** The Pacific days of creates shown, today included. */
    public const int DAYS = 7;

    /** The hours ahead the queue is counted for. */
    public const int HOURS = 24;

    public function __construct(
        private Silos $silos,
        private CreateQuotaStore $quotaStore,
        private ActivityLog $log,
        private QueuedSyncJobs $jobs,
        private SyncBackoff $backoff,
        private ProductionCheck $production,
    ) {}

    /**
     * @return array{
     *     status: array{state: string, label: string, detail: string},
     *     productionFix: string,
     *     quota: array{today: int, budget: int, resets: string, days: list<array{day: string, created: int}>},
     *     queue: ?array{ready: int, delayed: int, atReset: int, hours: list<array{hour: string, jobs: int}>},
     *     outcomes: array<string, int>,
     *     unreadable: bool
     * }
     */
    public function data(): array
    {
        $now = now()->getTimestamp();
        $quota = new CreateQuota($this->quotaStore, CreateQuota::budgetFrom(config('aether-listings-management.create_budget')), static fn (): int => $now);
        $jobs = $this->jobs->read();
        $resume = $quota->resumeAt();
        $days = array_map(
            fn (string $day): array => ['day' => $day, 'created' => $this->quotaStore->created($day)],
            CreateQuota::days($now, self::DAYS),
        );
        $counts = $this->log->counts($now - 86400);
        $outcomes = [];

        foreach ([Action::Create, Action::Update, Action::Review, Action::Error] as $action) {
            $outcomes[$action->value] = $counts[$action->value] ?? 0;
        }

        return [
            'status' => $this->status($now, $resume, (bool) ($jobs['running'] ?? false)),
            // What the live site has to set, only where a silo set to live is held back
            'productionFix' => $this->silos->capReason() === '' ? '' : $this->production->fix,
            'quota' => [
                'today' => $this->quotaStore->created(CreateQuota::day($now)),
                'budget' => $quota->budget(),
                'resets' => self::at(CreateQuota::nextReset($now)),
                'days' => $days,
            ],
            'queue' => $jobs === null ? null : self::queue($jobs['waiting'], $now, $resume),
            'outcomes' => $outcomes,
            'unreadable' => ! $this->log->readable(),
        ];
    }

    /**
     * The one state that says most about why nothing, or something, is happening.
     *
     * @return array{state: string, label: string, detail: string}
     */
    private function status(int $now, ?int $resume, bool $running): array
    {
        $modes = array_map(fn (int|string $silo): Mode => $this->silos->mode((string) $silo), array_keys($this->silos->silos));
        $on = array_filter($modes, static fn (Mode $mode): bool => $mode !== Mode::Off);

        if ($on === []) {
            return self::state('off', 'Off');
        }

        $backedOff = $this->backoff->until();

        if ($backedOff > $now) {
            return self::state('backed-off', 'Backed off until '.self::at($backedOff));
        }

        if ($resume !== null) {
            $left = Carbon::createFromTimestamp($resume)->diffForHumans(Carbon::createFromTimestamp($now), ['syntax' => CarbonInterface::DIFF_ABSOLUTE, 'parts' => 2]);

            return self::state('paused', 'Creates paused until '.self::at($resume).' (resets at Pacific midnight)', $left.' left');
        }

        if (array_filter($on, static fn (Mode $mode): bool => $mode === Mode::Live) === []) {
            return self::state('dry-run', 'Dry run', $this->silos->capReason());
        }

        return $running ? self::state('running', 'Running') : self::state('idle', 'Idle');
    }

    /**
     * @return array{state: string, label: string, detail: string}
     */
    private static function state(string $state, string $label, string $detail = ''): array
    {
        return ['state' => $state, 'label' => $label, 'detail' => $detail];
    }

    /**
     * @param  list<int>  $waiting  When each waiting job may start.
     * @param  ?int  $resume  When creates may go again, or null when one may go now.
     * @return array{ready: int, delayed: int, atReset: int, hours: list<array{hour: string, jobs: int}>}
     */
    private static function queue(array $waiting, int $now, ?int $resume): array
    {
        $ready = 0;
        $atReset = 0;
        $counts = array_fill(0, self::HOURS, 0);

        foreach ($waiting as $time) {
            if ($time <= $now) {
                $ready++;
            }

            // A job released to the reset can land a second or so before it
            if ($resume !== null && abs($time - $resume) <= 60) {
                $atReset++;
            }

            $hour = max(0, intdiv($time - $now, 3600));

            if (isset($counts[$hour])) {
                $counts[$hour]++;
            }
        }

        $zone = Values::str(config('app.timezone'));
        $hours = [];

        foreach ($counts as $hour => $jobs) {
            $hours[] = ['hour' => Carbon::createFromTimestamp($now + $hour * 3600, $zone)->format('D g:i A T'), 'jobs' => $jobs];
        }

        return ['ready' => $ready, 'delayed' => \count($waiting) - $ready, 'atReset' => $atReset, 'hours' => $hours];
    }

    /**
     * A Unix time as the Control Panel writes it, in the application's time zone.
     */
    private static function at(int $time): string
    {
        return Carbon::createFromTimestamp($time, Values::str(config('app.timezone')))->format('M j, g:i A T');
    }
}
