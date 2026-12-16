<?php

namespace Hyperlab\Dimona\Actions\DimonaPeriod;

use Carbon\CarbonImmutable;
use Hyperlab\Dimona\Data\DimonaPeriodData;
use Hyperlab\Dimona\Data\EmploymentData;
use Hyperlab\Dimona\Enums\DimonaPeriodState;
use Hyperlab\Dimona\Enums\WorkerType;
use Hyperlab\Dimona\Models\DimonaPeriod;
use Hyperlab\Dimona\Services\WorkerTypeExceptionService;
use Illuminate\Support\Collection;
use LogicException;

class ComputeExpectedDimonaPeriods
{
    private const string TIMEZONE = 'Europe/Brussels';

    /**
     * An occasional worker can be declared for at most this many consecutive days,
     * a longer series is declared as a single Other period.
     */
    private const int MAX_CONSECUTIVE_OCCASIONAL_DAYS = 2;

    private string $employerEnterpriseNumber;

    private string $workerSocialSecurityNumber;

    /**
     * The accepted periods of the employments that started before today, by employment id.
     *
     * @var array<string, DimonaPeriod>
     */
    private array $acceptedPastPeriods;

    /**
     * The accepted Other periods over a series of occasional work, by id.
     *
     * @var array<string, bool>
     */
    private array $seriesOfOccasionalWork;

    public function __construct(
        private readonly WorkerTypeExceptionService $workerTypeExceptionService
    ) {}

    public static function new(): static
    {
        return app(static::class);
    }

    /**
     * @param  Collection<EmploymentData>  $employments
     */
    public function execute(
        string $employerEnterpriseNumber,
        string $workerSocialSecurityNumber,
        Collection $employments
    ): Collection {
        $this->employerEnterpriseNumber = $employerEnterpriseNumber;
        $this->workerSocialSecurityNumber = $workerSocialSecurityNumber;
        $this->acceptedPastPeriods = $this->findAcceptedPastPeriods($employments);

        [$occasionalEmployments, $employments] = $employments
            ->each(fn (EmploymentData $employment) => $this->resolveWorkerType($employment))
            ->partition(fn (EmploymentData $employment) => $employment->workerType === WorkerType::Occasional);

        return $employments
            ->groupBy(fn (EmploymentData $employment) => $this->generateGroupingKey($employment))
            ->flatMap(fn (Collection $employments) => $this->createDimonaPeriods($employments))
            ->merge($this->createOccasionalDimonaPeriods($occasionalEmployments))
            ->values();
    }

    /**
     * The past is not declared again: an employment that started before today and belongs to an
     * accepted period keeps the worker type of that period, whatever exceptions came since. An
     * Other period over a series of occasional work stays part of its series.
     */
    private function resolveWorkerType(EmploymentData $employment): void
    {
        $acceptedPastPeriod = $this->acceptedPastPeriods[$employment->id] ?? null;

        if ($acceptedPastPeriod !== null) {
            $employment->workerType = $this->isSeriesOfOccasionalWork($acceptedPastPeriod)
                ? WorkerType::Occasional
                : $acceptedPastPeriod->worker_type;

            return;
        }

        $employment->workerType = $this->workerTypeExceptionService->resolveWorkerType(
            workerSocialSecurityNumber: $this->workerSocialSecurityNumber,
            workerType: $employment->workerType,
            employmentStartsAt: $employment->startsAt,
            jointCommissionNumber: $employment->jointCommissionNumber,
        );
    }

    private function generateGroupingKey(EmploymentData $employment): string
    {
        return json_encode([
            $employment->jointCommissionNumber,
            $employment->workerType->value,
            $this->formatDate($employment->startsAt),
        ]);
    }

    private function createDimonaPeriods(Collection $employments): Collection
    {
        return $employments
            ->sortBy('startsAt')
            ->reduce(
                function (Collection $dimonaPeriods, EmploymentData $employment) {
                    match ($employment->workerType) {
                        WorkerType::Flexi => $this->createOrUpdateFlexiPeriod($dimonaPeriods, $employment),
                        WorkerType::Student => $this->createOrUpdateStudentPeriod($dimonaPeriods, $employment),
                        WorkerType::Other => $this->createOrUpdateOtherPeriod($dimonaPeriods, $employment),
                        WorkerType::Occasional => throw new LogicException('Occasional employments are grouped per series of consecutive days.'),
                    };

                    return $dimonaPeriods;
                },
                new Collection
            );
    }

    private function createOrUpdateFlexiPeriod(Collection $dimonaPeriods, EmploymentData $employment): void
    {
        $dimonaPeriods->push(new DimonaPeriodData(
            employmentIds: [$employment->id],
            employerEnterpriseNumber: $this->employerEnterpriseNumber,
            workerSocialSecurityNumber: $this->workerSocialSecurityNumber,
            jointCommissionNumber: $employment->jointCommissionNumber,
            workerType: $employment->workerType,
            startDate: $this->formatDate($employment->startsAt),
            startHour: $this->formatHour($employment->startsAt),
            endDate: $this->formatDate($employment->endsAt),
            endHour: $this->formatHour($employment->endsAt),
            numberOfHours: null,
            location: $employment->location,
        ));
    }

    private function createOrUpdateStudentPeriod(Collection $dimonaPeriods, EmploymentData $employment): void
    {
        $numberOfHours = $employment->startsAt->diffInHours($employment->endsAt, true);
        /** @var DimonaPeriodData|null $lastDimonaPeriod */
        $lastDimonaPeriod = $dimonaPeriods->last();

        if ($lastDimonaPeriod) {
            $lastDimonaPeriod->employmentIds[] = $employment->id;
            $lastDimonaPeriod->numberOfHours += $numberOfHours;
        } else {
            $dimonaPeriods->push(new DimonaPeriodData(
                employmentIds: [$employment->id],
                employerEnterpriseNumber: $this->employerEnterpriseNumber,
                workerSocialSecurityNumber: $this->workerSocialSecurityNumber,
                jointCommissionNumber: $employment->jointCommissionNumber,
                workerType: $employment->workerType,
                startDate: $this->formatDate($employment->startsAt),
                startHour: null,
                endDate: $this->formatDate($employment->endsAt),
                endHour: null,
                numberOfHours: $numberOfHours,
                location: $employment->location,
            ));
        }
    }

    private function createOrUpdateOtherPeriod(Collection $dimonaPeriods, EmploymentData $employment): void
    {
        /** @var DimonaPeriodData|null $lastDimonaPeriod */
        $lastDimonaPeriod = $dimonaPeriods->last();

        if ($lastDimonaPeriod) {
            $lastDimonaPeriod->employmentIds[] = $employment->id;
        } else {
            $dimonaPeriods->push(new DimonaPeriodData(
                employmentIds: [$employment->id],
                employerEnterpriseNumber: $this->employerEnterpriseNumber,
                workerSocialSecurityNumber: $this->workerSocialSecurityNumber,
                jointCommissionNumber: $employment->jointCommissionNumber,
                workerType: $employment->workerType,
                startDate: $this->formatDate($employment->startsAt),
                startHour: null,
                endDate: $this->formatDate($employment->endsAt),
                endHour: null,
                numberOfHours: null,
                location: $employment->location,
            ));
        }
    }

    /**
     * Occasional employments are grouped per joint commission into series of consecutive days.
     * A short series is declared per day, a longer one as a single Other period.
     */
    private function createOccasionalDimonaPeriods(Collection $employments): Collection
    {
        return $employments
            ->groupBy(fn (EmploymentData $employment) => $employment->jointCommissionNumber)
            ->flatMap(fn (Collection $employments) => $this->groupIntoConsecutiveDays($employments))
            ->flatMap(fn (Collection $days) => $this->createPeriodsForSeries($days));
    }

    /**
     * A short series is declared per day, a longer one as a single Other period. Days that were
     * accepted as occasional before today stay so, and an Other period accepted over a series
     * keeps its start: the days around them are declared as Other from there.
     *
     * @param  Collection<string, Collection<EmploymentData>>  $days
     */
    private function createPeriodsForSeries(Collection $days): Collection
    {
        $hasAcceptedPastOtherPeriod = $days->flatten(1)->contains(
            fn (EmploymentData $employment) => $this->acceptedPastPeriodOf($employment)?->worker_type === WorkerType::Other
        );

        if ($days->count() <= self::MAX_CONSECUTIVE_OCCASIONAL_DAYS && ! $hasAcceptedPastOtherPeriod) {
            return $days->map(fn (Collection $employments) => $this->createOccasionalPeriod($employments))->values();
        }

        [$acceptedPastOccasionalDays, $otherDays] = $days->partition(
            fn (Collection $employments) => $employments->contains(
                fn (EmploymentData $employment) => $this->acceptedPastPeriodOf($employment)?->worker_type === WorkerType::Occasional
            )
        );

        return $acceptedPastOccasionalDays
            ->map(fn (Collection $employments) => $this->createOccasionalPeriod($employments))
            ->values()
            ->merge($this->groupIntoRuns($otherDays)->map(fn (Collection $run) => $this->createOtherPeriodForRun($run)));
    }

    /**
     * An Other period accepted over a series keeps its start. It can end earlier, but it keeps at
     * least three days: an Other period of two days is declared as one (see DimonaPayloadBuilder,
     * a night shift), which would leave its second day undeclared.
     *
     * @param  Collection<string, Collection<EmploymentData>>  $run
     */
    private function createOtherPeriodForRun(Collection $run): DimonaPeriodData
    {
        $dimonaPeriod = $this->createOtherPeriodForConsecutiveDays($run);

        $isAcceptedPastSeries = $run->flatten(1)->contains(
            fn (EmploymentData $employment) => $this->acceptedPastPeriodOf($employment)?->worker_type === WorkerType::Other
        );
        $minimumEndDate = CarbonImmutable::parse($dimonaPeriod->startDate)->addDays(self::MAX_CONSECUTIVE_OCCASIONAL_DAYS)->format('Y-m-d');

        if ($isAcceptedPastSeries && $dimonaPeriod->endDate < $minimumEndDate) {
            $dimonaPeriod->endDate = $minimumEndDate;
        }

        return $dimonaPeriod;
    }

    /**
     * @return Collection<Collection<string, Collection<EmploymentData>>> series of consecutive days, keyed by date,
     *                                                                    with the employments of each day sorted by start
     */
    private function groupIntoConsecutiveDays(Collection $employments): Collection
    {
        return $employments
            ->sortBy('startsAt')
            ->groupBy(fn (EmploymentData $employment) => $this->formatDate($employment->startsAt))
            ->reduce(
                function (Collection $series, Collection $employments, string $date) {
                    /** @var Collection|null $lastSeries */
                    $lastSeries = $series->last();
                    $lastDate = $lastSeries?->keys()->last();

                    if ($lastDate && CarbonImmutable::parse($lastDate)->addDay()->format('Y-m-d') === $date) {
                        $lastSeries->put($date, $employments);
                    } else {
                        $series->push(new Collection([$date => $employments]));
                    }

                    return $series;
                },
                new Collection
            );
    }

    /**
     * A single occasional period for all employments on one day, from the earliest start to the latest end.
     */
    private function createOccasionalPeriod(Collection $employments): DimonaPeriodData
    {
        /** @var EmploymentData $firstEmployment */
        $firstEmployment = $employments->first();
        $endsAt = $employments->max('endsAt');

        return new DimonaPeriodData(
            employmentIds: $employments->pluck('id')->all(),
            employerEnterpriseNumber: $this->employerEnterpriseNumber,
            workerSocialSecurityNumber: $this->workerSocialSecurityNumber,
            jointCommissionNumber: $firstEmployment->jointCommissionNumber,
            workerType: WorkerType::Occasional,
            startDate: $this->formatDate($firstEmployment->startsAt),
            startHour: $this->formatHour($firstEmployment->startsAt),
            endDate: $this->formatDate($endsAt),
            endHour: $this->formatHour($endsAt),
            numberOfHours: null,
            location: $firstEmployment->location,
        );
    }

    /**
     * A single Other period from the first to the last day of the series.
     */
    private function createOtherPeriodForConsecutiveDays(Collection $days): DimonaPeriodData
    {
        $employments = $days->flatten(1);

        /** @var EmploymentData $firstEmployment */
        $firstEmployment = $employments->first();

        return new DimonaPeriodData(
            employmentIds: $employments->pluck('id')->all(),
            employerEnterpriseNumber: $this->employerEnterpriseNumber,
            workerSocialSecurityNumber: $this->workerSocialSecurityNumber,
            jointCommissionNumber: $firstEmployment->jointCommissionNumber,
            workerType: WorkerType::Other,
            startDate: $this->formatDate($firstEmployment->startsAt),
            startHour: null,
            endDate: $this->formatDate($employments->max('endsAt')),
            endHour: null,
            numberOfHours: null,
            location: $firstEmployment->location,
        );
    }

    /**
     * @param  Collection<string, Collection<EmploymentData>>  $days  keyed by date, in order
     * @return Collection<Collection<string, Collection<EmploymentData>>> runs of consecutive days
     */
    private function groupIntoRuns(Collection $days): Collection
    {
        return $days->reduce(
            function (Collection $runs, Collection $employments, string $date) {
                /** @var Collection|null $lastRun */
                $lastRun = $runs->last();
                $lastDate = $lastRun?->keys()->last();

                if ($lastDate && CarbonImmutable::parse($lastDate)->addDay()->format('Y-m-d') === $date) {
                    $lastRun->put($date, $employments);
                } else {
                    $runs->push(new Collection([$date => $employments]));
                }

                return $runs;
            },
            new Collection
        );
    }

    /**
     * The accepted periods of the employments that started before today, by employment id.
     *
     * @param  Collection<EmploymentData>  $employments
     * @return array<string, DimonaPeriod>
     */
    private function findAcceptedPastPeriods(Collection $employments): array
    {
        $acceptedPeriods = DimonaPeriod::query()
            ->where('employer_enterprise_number', $this->employerEnterpriseNumber)
            ->where('worker_social_security_number', $this->workerSocialSecurityNumber)
            ->where('state', DimonaPeriodState::Accepted)
            ->whereHas('dimona_period_employments', fn ($query) => $query->whereIn('employment_id', $employments->pluck('id')))
            ->with('dimona_period_employments')
            ->get();

        $periodOf = fn (EmploymentData $employment): ?DimonaPeriod => $acceptedPeriods->first(
            fn (DimonaPeriod $dimonaPeriod) => $dimonaPeriod->dimona_period_employments->contains('employment_id', $employment->id)
        );

        // An Other period over a series of occasional work, rather than one of a single day:
        // the employments it was declared for start on more than one day.
        $this->seriesOfOccasionalWork = $acceptedPeriods
            ->filter(fn (DimonaPeriod $dimonaPeriod) => $dimonaPeriod->worker_type === WorkerType::Other
                && $employments
                    ->filter(fn (EmploymentData $employment) => $dimonaPeriod->dimona_period_employments->contains('employment_id', $employment->id))
                    ->map(fn (EmploymentData $employment) => $this->formatDate($employment->startsAt))
                    ->unique()
                    ->count() > 1)
            ->mapWithKeys(fn (DimonaPeriod $dimonaPeriod) => [$dimonaPeriod->getKey() => true])
            ->all();

        $today = CarbonImmutable::now(self::TIMEZONE)->format('Y-m-d');

        return $employments
            ->filter(fn (EmploymentData $employment) => $this->formatDate($employment->startsAt) < $today && $periodOf($employment) !== null)
            ->mapWithKeys(fn (EmploymentData $employment) => [$employment->id => $periodOf($employment)])
            ->all();
    }

    private function acceptedPastPeriodOf(EmploymentData $employment): ?DimonaPeriod
    {
        return $this->acceptedPastPeriods[$employment->id] ?? null;
    }

    private function isSeriesOfOccasionalWork(DimonaPeriod $dimonaPeriod): bool
    {
        return isset($this->seriesOfOccasionalWork[$dimonaPeriod->getKey()]);
    }

    private function formatDate(CarbonImmutable $date): string
    {
        return $date->setTimezone(self::TIMEZONE)->format('Y-m-d');
    }

    private function formatHour(CarbonImmutable $date): string
    {
        return $date->setTimezone(self::TIMEZONE)->format('H:i');
    }
}
