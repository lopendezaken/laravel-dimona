<?php

use Carbon\Carbon;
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

/*
 * The past is not declared again: an employment that started before today and belongs to an
 * accepted period keeps the worker type of that period. Only the end of an Other period over a
 * series of occasional work still follows the series, and so does a series of occasional work
 * that grows to more than two days: as the RSZ asks, it is declared as Other as a whole.
 */

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();

    $this->employerEnterpriseNumber = '0123456789';
    $this->workerSocialSecurityNumber = '12345678901';
    $this->period = CarbonPeriodImmutable::create('2025-09-30', '2025-10-31');

    fakeDimonaApi();
});

/**
 * Employments on the given days in joint commission 302, from 18:00 to 23:00, as the given type.
 */
function employmentsOnDays(array $days, WorkerType $workerType): Collection
{
    return EmploymentDataFactory::occasionalOnDays($days)->each(function (EmploymentData $employment) use ($workerType) {
        $employment->workerType = $workerType;
    });
}

function exceptionFor(WorkerType $workerType): void
{
    DimonaWorkerTypeException::query()->create([
        'social_security_number' => test()->workerSocialSecurityNumber,
        'worker_type' => $workerType,
        'starts_at' => '2025-01-01 00:00:00',
        'ends_at' => '2025-12-31 23:59:59',
    ]);
}

function syncLater(string $today, Collection $employments): void
{
    Carbon::setTestNow($today);
    test()->sentPayloads = new Collection;

    runSyncUntilDone($employments);
}

function pastOccasionalPeriod(string $day): DimonaPeriod
{
    return DimonaPeriod::query()->where('worker_type', WorkerType::Occasional)->where('start_date', $day)->sole();
}

function acceptedPeriods(): array
{
    return DimonaPeriod::query()
        ->where('state', DimonaPeriodState::Accepted)
        ->orderBy('start_date')
        ->get()
        ->map(fn (DimonaPeriod $period) => "{$period->worker_type->value} {$period->start_date}..{$period->end_date}")
        ->all();
}

it('keeps an Other period of a past day when the employment falls back to occasional since', function () {
    // Declared as Other before occasional work existed.
    exceptionFor(WorkerType::Flexi);
    runSyncUntilDone(employmentsOnDays(['2025-10-01'], WorkerType::Flexi));

    expect(acceptedPeriods())->toBe(['other 2025-10-01..2025-10-01']);

    config()->set('dimona.occasional_joint_commissions', [302]);
    syncLater('2025-10-02 12:00', employmentsOnDays(['2025-10-01', '2025-10-03'], WorkerType::Flexi));

    // Only the day to come is occasional.
    expect($this->sentPayloads->pluck('dimonaIn.features.workerType')->all())->toBe(['EXT'])
        ->and($this->sentPayloads->pluck('dimonaCancel')->filter())->toBeEmpty()
        ->and(acceptedPeriods())->toBe(['other 2025-10-01..2025-10-01', 'occasional 2025-10-03..2025-10-03']);
});

it('keeps a student period of a past day when the employment is declared as another type since', function () {
    runSyncUntilDone(employmentsOnDays(['2025-10-01', '2025-10-03'], WorkerType::Student));

    syncLater('2025-10-02 12:00', employmentsOnDays(['2025-10-01', '2025-10-03'], WorkerType::Flexi));

    expect($this->sentPayloads)->toHaveCount(2)
        ->and($this->sentPayloads[0]['dimonaCancel'])->not->toBeNull()
        ->and($this->sentPayloads[1]['dimonaIn']['features']['workerType'])->toBe('FLX')
        ->and($this->sentPayloads[1]['dimonaIn']['startDate'])->toBe('2025-10-03')
        ->and(acceptedPeriods())->toBe(['student 2025-10-01..2025-10-01', 'flexi 2025-10-03..2025-10-03']);
});

it('keeps the student periods of past days when an exception comes', function () {
    $days = ['2025-10-01', '2025-10-02', '2025-10-03', '2025-10-04', '2025-10-05'];
    runSyncUntilDone(employmentsOnDays($days, WorkerType::Student));

    exceptionFor(WorkerType::Student);
    syncLater('2025-10-04 12:00', employmentsOnDays($days, WorkerType::Student));

    // Today and tomorrow are no longer student work.
    expect($this->sentPayloads->pluck('dimonaCancel')->filter())->toHaveCount(2)
        ->and(acceptedPeriods())->toBe([
            'student 2025-10-01..2025-10-01',
            'student 2025-10-02..2025-10-02',
            'student 2025-10-03..2025-10-03',
            'other 2025-10-04..2025-10-04',
            'other 2025-10-05..2025-10-05',
        ]);
});

it('cancels the occasional periods of a series over today and declares Other from its first day when it grows to three days', function () {
    runSyncUntilDone(EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02']));

    syncLater('2025-10-02 12:00', EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02', '2025-10-03']));

    // First the cancellations of both days, then a single Other period over the whole series.
    expect($this->sentPayloads)->toHaveCount(3)
        ->and($this->sentPayloads[0]['dimonaCancel'])->not->toBeNull()
        ->and($this->sentPayloads[1]['dimonaCancel'])->not->toBeNull()
        ->and($this->sentPayloads[2]['dimonaIn'])->toMatchArray(['startDate' => '2025-10-01', 'endDate' => '2025-10-03'])
        ->and($this->sentPayloads[2]['dimonaIn']['features']['workerType'])->toBe('OTH')
        ->and(acceptedPeriods())->toBe(['other 2025-10-01..2025-10-03'])
        ->and(DimonaPeriod::query()->where('worker_type', WorkerType::Occasional)->pluck('state')->all())
        ->toBe([DimonaPeriodState::Cancelled, DimonaPeriodState::Cancelled]);
});

it('cancels the occasional periods of past days and declares Other from the first day when a series grows to four days', function () {
    runSyncUntilDone(EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02']));

    syncLater('2025-10-03 12:00', EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02', '2025-10-03', '2025-10-04']));

    expect($this->sentPayloads)->toHaveCount(3)
        ->and($this->sentPayloads[0]['dimonaCancel'])->not->toBeNull()
        ->and($this->sentPayloads[1]['dimonaCancel'])->not->toBeNull()
        ->and($this->sentPayloads[2]['dimonaIn'])->toMatchArray(['startDate' => '2025-10-01', 'endDate' => '2025-10-04'])
        ->and(acceptedPeriods())->toBe(['other 2025-10-01..2025-10-04']);
});

it('declares the Other period of a series over today when the cancellation of a past occasional period is refused', function () {
    runSyncUntilDone(EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02']));

    $this->dimonaResultFor = fn (array $payload) => isset($payload['dimonaCancel']) && $payload['dimonaCancel']['periodId'] === intval(pastOccasionalPeriod('2025-10-01')->reference) ? 'B' : 'A';
    syncLater('2025-10-02 12:00', EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02', '2025-10-03']));

    expect($this->sentPayloads->pluck('dimonaIn')->filter()->sole())->toMatchArray(['startDate' => '2025-10-01', 'endDate' => '2025-10-03'])
        ->and(pastOccasionalPeriod('2025-10-01')->state)->toBe(DimonaPeriodState::Failed)
        ->and(pastOccasionalPeriod('2025-10-02')->state)->toBe(DimonaPeriodState::Cancelled)
        ->and(acceptedPeriods())->toBe(['other 2025-10-01..2025-10-03']);

    // The refused cancellation is not retried.
    syncLater('2025-10-02 13:00', EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02', '2025-10-03']));

    expect($this->sentPayloads)->toBeEmpty();
});

it('keeps an Other period over a series that started in the past', function () {
    runSyncUntilDone(EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02', '2025-10-03']));

    syncLater('2025-10-03 12:00', EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02', '2025-10-03']));

    expect($this->sentPayloads)->toBeEmpty()
        ->and(acceptedPeriods())->toBe(['other 2025-10-01..2025-10-03']);
});

it('keeps the occasional periods of a series of two past days', function () {
    runSyncUntilDone(EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02']));

    // Not the next day: a day without work splits the series.
    syncLater('2025-10-03 12:00', EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02', '2025-10-04']));

    expect($this->sentPayloads->pluck('dimonaCancel')->filter())->toBeEmpty()
        ->and($this->sentPayloads->pluck('dimonaIn')->filter()->sole())->toMatchArray(['startDate' => '2025-10-04'])
        ->and(acceptedPeriods())->toBe([
            'occasional 2025-10-01..2025-10-01',
            'occasional 2025-10-02..2025-10-02',
            'occasional 2025-10-04..2025-10-04',
        ]);
});

it('extends an Other period over a series that started in the past', function () {
    runSyncUntilDone(EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02', '2025-10-03']));

    syncLater('2025-10-03 12:00', EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02', '2025-10-03', '2025-10-04']));

    expect($this->sentPayloads)->toHaveCount(1)
        ->and($this->sentPayloads[0]['dimonaUpdate'])->toMatchArray(['startDate' => '2025-10-01', 'endDate' => '2025-10-04'])
        ->and(acceptedPeriods())->toBe(['other 2025-10-01..2025-10-04']);
});

it('shortens an Other period over a series that started in the past', function () {
    runSyncUntilDone(EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02', '2025-10-03', '2025-10-04', '2025-10-05']));

    syncLater('2025-10-03 12:00', EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02', '2025-10-03']));

    expect($this->sentPayloads)->toHaveCount(1)
        ->and($this->sentPayloads[0]['dimonaUpdate'])->toMatchArray(['startDate' => '2025-10-01', 'endDate' => '2025-10-03'])
        ->and(acceptedPeriods())->toBe(['other 2025-10-01..2025-10-03']);
});

it('shortens an Other period over a series that started in the past to two days, instead of going back to occasional', function () {
    runSyncUntilDone(EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02', '2025-10-03', '2025-10-04']));

    syncLater('2025-10-03 12:00', EmploymentDataFactory::occasionalOnDays(['2025-10-01', '2025-10-02']));

    expect($this->sentPayloads)->toHaveCount(1)
        ->and($this->sentPayloads[0]['dimonaUpdate'])->toMatchArray(['startDate' => '2025-10-01', 'endDate' => '2025-10-02'])
        ->and(acceptedPeriods())->toBe(['other 2025-10-01..2025-10-02']);
});

it('keeps a flexi period of a past day whose hours are updated in the same sync as an exception comes', function () {
    runSyncUntilDone(employmentsOnDays(['2025-10-01', '2025-10-03'], WorkerType::Flexi));

    exceptionFor(WorkerType::Flexi);
    config()->set('dimona.occasional_joint_commissions', [302]);
    $employments = employmentsOnDays(['2025-10-01', '2025-10-03'], WorkerType::Flexi);
    $employments[0]->endsAt = $employments[0]->endsAt->addMinutes(30);

    // The cancellation goes first; the next run finds the past period outdated.
    syncLater('2025-10-02 12:00', $employments);

    expect($this->sentPayloads->pluck('dimonaUpdate')->filter()->sole())->toMatchArray(['startDate' => '2025-10-01', 'endHour' => '2330'])
        ->and(acceptedPeriods())->toBe(['flexi 2025-10-01..2025-10-01', 'occasional 2025-10-03..2025-10-03']);
});

it('still updates the hours of a flexi period of a past day', function () {
    runSyncUntilDone(employmentsOnDays(['2025-10-01'], WorkerType::Flexi));

    $employments = employmentsOnDays(['2025-10-01'], WorkerType::Flexi);
    $employments[0]->endsAt = $employments[0]->endsAt->addHour();

    syncLater('2025-10-02 12:00', $employments);

    expect($this->sentPayloads)->toHaveCount(1)
        ->and($this->sentPayloads[0]['dimonaUpdate']['endHour'])->toBe('0000');
});
