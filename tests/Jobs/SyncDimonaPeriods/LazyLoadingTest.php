<?php

use Carbon\CarbonPeriodImmutable;
use Hyperlab\Dimona\Enums\DimonaPeriodState;
use Hyperlab\Dimona\Enums\WorkerType;
use Hyperlab\Dimona\Models\DimonaPeriod;
use Hyperlab\Dimona\Tests\Factories\EmploymentDataFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    Model::preventLazyLoading();

    $this->employerEnterpriseNumber = '0123456789';
    $this->workerSocialSecurityNumber = '12345678901';
    $this->period = CarbonPeriodImmutable::create('2025-10-01', '2025-10-31');

    fakeDimonaApi();
});

afterEach(function () {
    Model::preventLazyLoading(false);
});

it('syncs two pending periods in one run without lazy loading', function () {
    runSyncUntilDone(collect([
        EmploymentDataFactory::new()->workerType(WorkerType::Other)
            ->startsAt('2025-10-01 07:00')->endsAt('2025-10-01 12:00')->create(),
        EmploymentDataFactory::new()->workerType(WorkerType::Other)
            ->startsAt('2025-10-08 07:00')->endsAt('2025-10-08 12:00')->create(),
    ]));

    expect(DimonaPeriod::query()->count())->toBe(2)
        ->and(DimonaPeriod::query()->pluck('state')->unique()->all())->toBe([DimonaPeriodState::Accepted]);
});
