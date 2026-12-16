<?php

use Carbon\CarbonPeriodImmutable;
use Hyperlab\Dimona\Enums\DimonaDeclarationState;
use Hyperlab\Dimona\Enums\DimonaDeclarationType;
use Hyperlab\Dimona\Enums\DimonaPeriodState;
use Hyperlab\Dimona\Enums\WorkerType;
use Hyperlab\Dimona\Events\DimonaPeriodStateUpdated;
use Hyperlab\Dimona\Jobs\SyncDimonaPeriodsJob;
use Hyperlab\Dimona\Models\DimonaDeclaration;
use Hyperlab\Dimona\Models\DimonaPeriod;
use Hyperlab\Dimona\Tests\Factories\EmploymentDataFactory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();

    $this->employerEnterpriseNumber = '0123456789';
    $this->workerSocialSecurityNumber = '12345678901';
    $this->period = CarbonPeriodImmutable::create('2025-10-01', '2025-10-31');
});

// Lazy loading is prevented for every test (see TestCase), as in the apps that use this package.
it('syncs two pending periods in one run without lazy loading', function () {
    fakeDimonaApi();

    runSyncUntilDone(collect([
        EmploymentDataFactory::new()->workerType(WorkerType::Other)
            ->startsAt('2025-10-01 07:00')->endsAt('2025-10-01 12:00')->create(),
        EmploymentDataFactory::new()->workerType(WorkerType::Other)
            ->startsAt('2025-10-08 07:00')->endsAt('2025-10-08 12:00')->create(),
    ]));

    expect(DimonaPeriod::query()->count())->toBe(2)
        ->and(DimonaPeriod::query()->pluck('state')->unique()->all())->toBe([DimonaPeriodState::Accepted]);
});

describe('when the Dimona API rejects the follow-up of two pending periods', function () {
    beforeEach(function () {
        foreach (['2025-10-01', '2025-10-08'] as $day) {
            $dimonaPeriod = DimonaPeriod::factory()->withEmployments(["employment-{$day}"])->create([
                'employer_enterprise_number' => $this->employerEnterpriseNumber,
                'worker_social_security_number' => $this->workerSocialSecurityNumber,
                'start_date' => $day,
                'end_date' => $day,
                'state' => DimonaPeriodState::Pending,
                'reference' => "period-{$day}",
            ]);

            DimonaDeclaration::factory()->create([
                'dimona_period_id' => $dimonaPeriod->id,
                'type' => DimonaDeclarationType::In,
                'state' => DimonaDeclarationState::Accepted,
                'reference' => "in-{$day}",
                'created_at' => '2025-09-30 08:00:00',
            ]);

            DimonaDeclaration::factory()->create([
                'dimona_period_id' => $dimonaPeriod->id,
                'type' => DimonaDeclarationType::Update,
                'state' => DimonaDeclarationState::Pending,
                'reference' => "update-{$day}",
                'created_at' => '2025-09-30 09:00:00',
            ]);
        }

        Http::fake([
            config('dimona.oauth_endpoint') => Http::response(['access_token' => 'fake-token', 'expires_in' => 3600]),
            '*/declarations/*' => Http::response(['message' => 'Invalid request'], 400),
        ]);
    });

    it('lets a listener of the state update load the relations of the period', function () {
        $employmentsSeen = [];
        $declarationsSeen = [];

        Event::listen(function (DimonaPeriodStateUpdated $event) use (&$employmentsSeen, &$declarationsSeen) {
            $employmentsSeen[] = $event->dimonaPeriod->dimona_period_employments->count();
            $declarationsSeen[] = $event->dimonaPeriod->dimona_declarations->count();
        });

        (new SyncDimonaPeriodsJob(
            $this->employerEnterpriseNumber,
            $this->workerSocialSecurityNumber,
            $this->period,
            collect(),
        ))->handle();

        expect(DimonaPeriod::query()->pluck('state')->unique()->all())->toBe([DimonaPeriodState::Failed])
            ->and($employmentsSeen)->toBe([1, 1])
            ->and($declarationsSeen)->toBe([2, 2]);
    });
});
