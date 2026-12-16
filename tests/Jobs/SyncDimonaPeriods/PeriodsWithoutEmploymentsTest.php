<?php

use Carbon\CarbonPeriodImmutable;
use Hyperlab\Dimona\Enums\DimonaPeriodState;
use Hyperlab\Dimona\Enums\WorkerType;
use Hyperlab\Dimona\Models\DimonaPeriod;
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

function makePeriodWithoutEmployments(array $attributes): DimonaPeriod
{
    return DimonaPeriod::factory()->create(array_merge([
        'employer_enterprise_number' => test()->employerEnterpriseNumber,
        'worker_social_security_number' => test()->workerSocialSecurityNumber,
        'joint_commission_number' => 302,
        'worker_type' => WorkerType::Flexi,
        'start_date' => '2025-10-01',
        'start_hour' => '08:00',
        'end_date' => '2025-10-01',
        'end_hour' => '12:00',
    ], $attributes));
}

it('does not declare a new period without employments', function () {
    $period = makePeriodWithoutEmployments(['state' => DimonaPeriodState::New]);

    runSyncUntilDone(new Collection);

    expect($this->sentPayloads)->toBeEmpty()
        ->and($period->refresh()->state)->toBe(DimonaPeriodState::New);
});

it('declares a reused new period with the fields of its employment', function () {
    $period = makePeriodWithoutEmployments(['state' => DimonaPeriodState::New]);

    runSyncUntilDone(new Collection([
        EmploymentDataFactory::new()
            ->jointCommissionNumber(302)
            ->workerType(WorkerType::Flexi)
            ->startsAt('2025-10-01 18:00')
            ->endsAt('2025-10-01 23:00')
            ->create(),
    ]));

    expect(DimonaPeriod::query()->sole()->id)->toBe($period->id)
        ->and($this->sentPayloads)->toHaveCount(1)
        ->and($this->sentPayloads[0]['dimonaIn'])->toMatchArray([
            'startDate' => '2025-10-01',
            'startHour' => '1800',
            'endHour' => '2300',
        ])
        ->and($period->refresh()->state)->toBe(DimonaPeriodState::Accepted);
});

it('cancels an outdated period without employments instead of updating it', function () {
    $period = makePeriodWithoutEmployments([
        'state' => DimonaPeriodState::Outdated,
        'reference' => '555',
    ]);

    runSyncUntilDone(new Collection);

    expect($this->sentPayloads)->toHaveCount(1)
        ->and($this->sentPayloads[0]['dimonaCancel'])->toBe(['periodId' => 555])
        ->and($period->refresh()->state)->toBe(DimonaPeriodState::Cancelled);
});

it('marks a period as failed when the API rejects its cancellation', function (array $attributes) {
    $period = makePeriodWithoutEmployments($attributes);
    $this->dimonaResultFor = fn (array $payload) => isset($payload['dimonaCancel']) ? 'invalid' : 'A';

    runSyncUntilDone(new Collection);

    expect($this->sentPayloads)->toHaveCount(1)
        ->and($this->sentPayloads[0])->toHaveKey('dimonaCancel')
        ->and($period->refresh()->state)->toBe(DimonaPeriodState::Failed);
})->with([
    'accepted' => [['state' => DimonaPeriodState::Accepted, 'reference' => '555']],
    'outdated' => [['state' => DimonaPeriodState::Outdated, 'reference' => '555']],
]);
