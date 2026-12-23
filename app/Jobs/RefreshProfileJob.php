<?php

namespace App\Jobs;

use App\Services\OnlyFans\Clients\FansApiClient;
use App\Services\OnlyFans\Exceptions\MissingFansApiKey;
use App\Services\OnlyFans\Parsers\ProfileParser;
use App\Services\OnlyFans\Repositories\ProfileRepository;
use App\Services\OnlyFans\Simulation\IncidentWorkload;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

class RefreshProfileJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 20;

    public function __construct(
        public int $profileId,
        public string $token,
        public ?IncidentWorkload $workload = null,
    ) {
        $this->onQueue($workload?->queue() ?? 'profiles');
    }

    public function handle(
        FansApiClient $client,
        ProfileParser $parser,
        ProfileRepository $repository,
    ): void {
        $lock = Cache::lock("profiles:executing:{$this->profileId}", 45);
        if (! $lock->get()) {
            $this->skip('overlap');

            return;
        }

        try {
            $this->refresh($client, $parser, $repository);
        } finally {
            $lock->release();
        }
    }

    private function skip(string $reason): void
    {
        Log::info('profile.refresh.skipped', [
            'profile_id' => $this->profileId,
            'account' => $this->workload?->account ?? 'default',
            'job_id' => $this->job?->getJobId(),
            'attempt' => $this->attempts(),
            'reason' => $reason,
        ]);
    }

    private function refresh(
        FansApiClient $client,
        ProfileParser $parser,
        ProfileRepository $repository,
    ): void {
        $profile = $repository->beginAttempt(
            $this->profileId,
            $this->token,
        );

        if ($profile === null) {
            $this->skip('inactive_or_deferred');

            return;
        }

        $context = [
            'account' => $this->workload?->account ?? 'default',
            'profile_id' => $profile->id,
            'username' => $profile->username,
            'job_id' => $this->job?->getJobId(),
            'attempt' => $this->attempts(),
        ];

        Log::info('profile.refresh.started', $context);

        try {
            $response = $this->workload?->fetch($profile->username, $this->attempts()) ?? $client->fetch($profile->username);

            $data = $parser->parse($response);

            $result = $repository->save(
                $profile->id,
                $this->token,
                $data,
            );

            if ($result === 'stale') {
                $repository->recordFailure(
                    $profile->id,
                    $this->token,
                    'stale_revision',
                );
            }

            Log::info('profile.refresh.finished', [
                ...$context,
                'result' => $result,
            ]);
        } catch (RequestException $exception) {
            $status = $exception->response->status();

            if ($status === 429) {
                $retryAfter = $exception->response->header('Retry-After');

                $delay = $this->retryDelay();

                if ($retryAfter !== null && ctype_digit($retryAfter)) {
                    $delay = max($delay, (int) $retryAfter);
                }

                $this->retryOrFail($repository, $delay, 'rate_limited', $context);

                return;
            }

            if ($status === 408 || $status >= 500) {
                $this->retryOrFail(
                    $repository,
                    $this->retryDelay(),
                    "upstream_http_{$status}",
                    $context,
                );

                return;
            }

            $this->failWith($repository, "permanent_http_{$status}", $context, suspend: true);
        } catch (ConnectionException $exception) {
            $this->retryOrFail(
                $repository,
                $this->retryDelay(),
                'connection_failed',
                $context,
            );
        } catch (MissingFansApiKey $exception) {
            $this->failWith($repository, 'missing_fansapi_key', $context, suspend: true);
        } catch (UnexpectedValueException $exception) {
            $this->failWith($repository, 'invalid_profile_response', $context, suspend: true);
        }
    }

    private function retryDelay(): int
    {
        $backoff = min(60, 2 ** $this->attempts());

        return $backoff + random_int(1, 5);
    }

    private function retryOrFail(
        ProfileRepository $repository,
        int $delay,
        string $reason,
        array $context,
    ): void {
        if ($this->attempts() >= $this->tries) {
            $this->failWith($repository, $reason, $context);

            return;
        }

        Log::warning('profile.refresh.retrying', [
            ...$context,
            'reason' => $reason,
            'delay_seconds' => $delay,
        ]);

        $repository->defer($this->profileId, $this->token, $delay);
        $this->release($delay);
    }

    private function failWith(
        ProfileRepository $repository,
        string $reason,
        array $context,
        bool $suspend = false,
    ): void {
        $repository->recordFailure(
            $this->profileId,
            $this->token,
            $reason,
            $suspend,
        );

        Log::error('profile.refresh.failed', [
            ...$context,
            'reason' => $reason,
        ]);

        $this->fail(new RuntimeException($reason));
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 15, 30, 60];
    }

    public function failed(?Throwable $exception): void
    {
        app(ProfileRepository::class)->recordFailure(
            $this->profileId,
            $this->token,
            'job_failed',
        );

        Log::error('profile.refresh.job_failed', [
            'profile_id' => $this->profileId,
            'exception_type' => $exception ? $exception::class : null,
        ]);
    }
}
