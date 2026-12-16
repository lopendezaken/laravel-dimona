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

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();

    $this->employerEnterpriseNumber = '0123456789';
    $this->workerSocialSecurityNumber = '12345678901';
    $this->period = CarbonPeriodImmutable::create('2025-10-01', '2025-10-31');

    fakeDimonaApi();
});

it('declares occasional periods as EXT with hours', function () {
    runSyncUntilDone(EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02']));

    expect($this->sentPayloads)->toHaveCount(2)
        ->and($this->sentPayloads->pluck('dimonaIn.features.workerType')->all())->toBe(['EXT', 'EXT'])
        ->and($this->sentPayloads[0]['dimonaIn'])->toMatchArray([
            'startDate' => '2025-10-01',
            'startHour' => '1800',
            'endDate' => '2025-10-01',
            'endHour' => '2300',
        ])
        ->and(DimonaPeriod::query()->pluck('state')->unique()->all())->toBe([DimonaPeriodState::Accepted]);
});

it('cancels the EXT periods and declares a single OTH when a third consecutive day is added', function () {
    runSyncUntilDone(EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02']));
    $this->sentPayloads = new Collection;

    runSyncUntilDone(EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02', '2025-10-03']));

    expect($this->sentPayloads)->toHaveCount(3)
        ->and($this->sentPayloads[0])->toHaveKey('dimonaCancel')
        ->and($this->sentPayloads[1])->toHaveKey('dimonaCancel')
        ->and($this->sentPayloads[2]['dimonaIn'])->toBe([
            'features' => [
                'jointCommissionNumber' => 'XXX',
                'workerType' => 'OTH',
            ],
            'startDate' => '2025-10-01',
            'endDate' => '2025-10-03',
        ]);

    $occasional = DimonaPeriod::query()->where('worker_type', WorkerType::Occasional)->get();
    $other = DimonaPeriod::query()->where('worker_type', WorkerType::Other)->sole();

    expect($occasional->pluck('state')->unique()->all())->toBe([DimonaPeriodState::Cancelled])
        ->and($other->state)->toBe(DimonaPeriodState::Accepted);
});

it('declares the OTH when the cancellation of an EXT period is refused', function () {
    runSyncUntilDone(EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02']));
    $this->sentPayloads = new Collection;
    $this->dimonaResultFor = fn (array $payload) => isset($payload['dimonaCancel']) ? 'B' : 'A';

    runSyncUntilDone(EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02', '2025-10-03']));

    $occasional = DimonaPeriod::query()->where('worker_type', WorkerType::Occasional)->get();
    $other = DimonaPeriod::query()->where('worker_type', WorkerType::Other)->sole();

    expect($this->sentPayloads)->toHaveCount(3)
        ->and($this->sentPayloads[0])->toHaveKey('dimonaCancel')
        ->and($this->sentPayloads[1])->toHaveKey('dimonaCancel')
        ->and($this->sentPayloads[2]['dimonaIn']['features']['workerType'])->toBe('OTH')
        ->and($occasional->pluck('state')->unique()->all())->toBe([DimonaPeriodState::Failed])
        ->and($other->state)->toBe(DimonaPeriodState::Accepted);

    // The refused cancellations are not retried
    $this->sentPayloads = new Collection;

    runSyncUntilDone(EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02', '2025-10-03']));

    expect($this->sentPayloads)->toBeEmpty();
});

it('cancels the OTH period and declares EXT periods when the series shrinks to two days', function () {
    runSyncUntilDone(EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02', '2025-10-03']));
    $this->sentPayloads = new Collection;

    runSyncUntilDone(EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02']));

    expect($this->sentPayloads)->toHaveCount(3)
        ->and($this->sentPayloads[0])->toHaveKey('dimonaCancel')
        ->and($this->sentPayloads[1]['dimonaIn']['features']['workerType'])->toBe('EXT')
        ->and($this->sentPayloads[2]['dimonaIn']['features']['workerType'])->toBe('EXT')
        ->and(collect([$this->sentPayloads[1], $this->sentPayloads[2]])->pluck('dimonaIn.startDate')->sort()->values()->all())
        ->toBe(['2025-10-01', '2025-10-02']);

    $other = DimonaPeriod::query()->where('worker_type', WorkerType::Other)->sole();
    $occasional = DimonaPeriod::query()->where('worker_type', WorkerType::Occasional)->get();

    expect($other->state)->toBe(DimonaPeriodState::Cancelled)
        ->and($occasional)->toHaveCount(2)
        ->and($occasional->pluck('state')->unique()->all())->toBe([DimonaPeriodState::Accepted]);
});

it('updates the end date of the OTH period when a fourth consecutive day is added', function () {
    runSyncUntilDone(EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02', '2025-10-03']));
    $this->sentPayloads = new Collection;

    runSyncUntilDone(EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02', '2025-10-03', '2025-10-04']));

    $other = DimonaPeriod::query()->sole();

    expect($this->sentPayloads)->toHaveCount(1)
        ->and($this->sentPayloads[0]['dimonaUpdate'])->toBe([
            'periodId' => intval($other->reference),
            'startDate' => '2025-10-01',
            'endDate' => '2025-10-04',
        ])
        ->and($other->state)->toBe(DimonaPeriodState::Accepted)
        ->and($other->end_date)->toBe('2025-10-04');
});

/**
 * Flexi employments on the given days, with the hours and joint commission of occasionalOn().
 */
function flexiEmploymentsOnDays(array $days): Collection
{
    return EmploymentDataFactory::occasionalOnDays($days)->each(function (EmploymentData $employment) {
        $employment->workerType = WorkerType::Flexi;
    });
}

describe('fallback from flexi', function () {

    beforeEach(function () {
        config()->set('dimona.occasional_joint_commissions', [302]);

        DimonaWorkerTypeException::query()->create([
            'social_security_number' => $this->workerSocialSecurityNumber,
            'worker_type' => WorkerType::Flexi,
            'starts_at' => '2025-10-01 00:00:00',
            'ends_at' => '2025-12-31 23:59:59',
        ]);
    });

    it('declares flexi employments within an exception as EXT', function () {
        runSyncUntilDone(flexiEmploymentsOnDays(['2025-10-01', '2025-10-02']));

        expect($this->sentPayloads->pluck('dimonaIn.features.workerType')->all())->toBe(['EXT', 'EXT']);
    });

    it('declares three consecutive flexi days within an exception as a single OTH', function () {
        runSyncUntilDone(flexiEmploymentsOnDays(['2025-10-01', '2025-10-02', '2025-10-03']));

        expect($this->sentPayloads)->toHaveCount(1)
            ->and($this->sentPayloads[0]['dimonaIn'])->toMatchArray([
                'startDate' => '2025-10-01',
                'endDate' => '2025-10-03',
            ])
            ->and($this->sentPayloads[0]['dimonaIn']['features']['workerType'])->toBe('OTH');
    });

});
