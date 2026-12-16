<?php

use Hyperlab\Dimona\Jobs\SyncDimonaPeriodsJob;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * Fake the Dimona API: every declaration is processed as soon as it is sent.
 * The sent payloads are collected in test()->sentPayloads. A declaration is accepted,
 * unless test()->dimonaResultFor (a closure that gets the payload) returns another result:
 * 'B' for refused, or 'invalid' for a request the API rejects right away.
 */
function fakeDimonaApi(): void
{
    test()->sentPayloads = new Collection;
    test()->dimonaResultFor = fn (array $payload) => 'A';

    Http::fake(function (Request $request) {
        if ($request->url() === config('dimona.oauth_endpoint')) {
            return Http::response(['access_token' => 'fake-token', 'expires_in' => 3600]);
        }

        if ($request->method() === 'POST') {
            test()->sentPayloads->push($request->data());

            if ((test()->dimonaResultFor)($request->data()) === 'invalid') {
                return Http::response(['message' => 'Invalid request'], 400);
            }

            return Http::response([], 201, ['Location' => 'declarations/declaration-ref-'.test()->sentPayloads->count()]);
        }

        $number = (int) Str::afterLast($request->url(), '-');
        $result = (test()->dimonaResultFor)(test()->sentPayloads[$number - 1]);

        return Http::response([
            'declarationStatus' => [
                'period' => ['id' => '100'.$number],
                'result' => $result,
                'anomalies' => $result === 'B' ? [['code' => '00000-000', 'description' => 'Refused']] : [],
            ],
        ]);
    });
}

/**
 * Run the job, and the jobs it dispatches, until there is nothing left to do.
 */
function runSyncUntilDone(Collection $employments): void
{
    for ($loop = 0; $loop < 10; $loop++) {
        $pushedBefore = Queue::pushed(SyncDimonaPeriodsJob::class)->count();

        (new SyncDimonaPeriodsJob(
            test()->employerEnterpriseNumber,
            test()->workerSocialSecurityNumber,
            test()->period,
            $employments,
        ))->handle();

        if (Queue::pushed(SyncDimonaPeriodsJob::class)->count() === $pushedBefore) {
            return;
        }
    }

    throw new RuntimeException('The sync did not settle.');
}
