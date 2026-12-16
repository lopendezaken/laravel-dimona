<?php

use Carbon\CarbonPeriodImmutable;
use Hyperlab\Dimona\Data\EmploymentData;
use Hyperlab\Dimona\Enums\DimonaPeriodState;
use Hyperlab\Dimona\Enums\WorkerType;
use Hyperlab\Dimona\Models\DimonaPeriod;
use Hyperlab\Dimona\Models\DimonaWorkerTypeException;
use Hyperlab\Dimona\Tests\Factories\EmploymentDataFactory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Helpers.php';

/**
 * An employment belongs to a single active period: when it is linked to another period,
 * the period it belonged to is cancelled. This holds for every worker type, without any config.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();

    $this->employerEnterpriseNumber = '0123456789';
    $this->workerSocialSecurityNumber = '12345678901';
    $this->period = CarbonPeriodImmutable::create('2025-10-01', '2025-10-31');

    fakeDimonaApi();
});

function flexiEmploymentOn(string $day): EmploymentData
{
    return EmploymentDataFactory::new()
        ->id('emp-1')
        ->jointCommissionNumber(302)
        ->workerType(WorkerType::Flexi)
        ->startsAt("{$day} 18:00")
        ->endsAt("{$day} 23:00")
        ->create();
}

it('cancels an accepted FLX period when the employment becomes OTH through an exception', function () {
    runSyncUntilDone(new Collection([flexiEmploymentOn('2025-10-01')]));
    $flexi = DimonaPeriod::query()->sole();
    $this->sentPayloads = new Collection;

    DimonaWorkerTypeException::query()->create([
        'social_security_number' => $this->workerSocialSecurityNumber,
        'worker_type' => WorkerType::Flexi,
        'starts_at' => '2025-10-01 00:00:00',
        'ends_at' => '2025-12-31 23:59:59',
    ]);

    runSyncUntilDone(new Collection([flexiEmploymentOn('2025-10-01')]));

    $other = DimonaPeriod::query()->whereKeyNot($flexi->id)->sole();

    expect($this->sentPayloads)->toHaveCount(2)
        ->and($this->sentPayloads[0]['dimonaCancel'])->toBe(['periodId' => intval($flexi->reference)])
        ->and($this->sentPayloads[1]['dimonaIn']['features']['workerType'])->toBe('OTH')
        ->and($flexi->refresh()->state)->toBe(DimonaPeriodState::Cancelled)
        ->and($other->worker_type)->toBe(WorkerType::Other)
        ->and($other->state)->toBe(DimonaPeriodState::Accepted);
});

it('cancels the FLX period of the old day when a flexi employment moves to another day', function () {
    runSyncUntilDone(new Collection([flexiEmploymentOn('2025-10-01')]));
    $oldDay = DimonaPeriod::query()->sole();
    $this->sentPayloads = new Collection;

    runSyncUntilDone(new Collection([flexiEmploymentOn('2025-10-02')]));

    $newDay = DimonaPeriod::query()->whereKeyNot($oldDay->id)->sole();

    expect($this->sentPayloads)->toHaveCount(2)
        ->and($this->sentPayloads[0]['dimonaCancel'])->toBe(['periodId' => intval($oldDay->reference)])
        ->and($this->sentPayloads[1]['dimonaIn'])->toMatchArray(['startDate' => '2025-10-02', 'endDate' => '2025-10-02'])
        ->and($oldDay->refresh()->state)->toBe(DimonaPeriodState::Cancelled)
        ->and($newDay->state)->toBe(DimonaPeriodState::Accepted);
});
