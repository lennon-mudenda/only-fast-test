<?php

namespace App\Services\OnlyFans;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Services\OnlyFans\Simulation\IncidentWorkload;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ProfileRefreshService
{
    private const int RecoveryMinutes = 15;

    /**
     * @throws \Throwable
     */
    public function request(string $username, bool $force = false, ?IncidentWorkload $workload = null): ?Profile
    {
        $username = strtolower(trim($username));

        $pattern = $workload === null ? '/^[a-z0-9_][a-z0-9_.]{0,99}$/' : '/^incident:[a-z0-9]+\.[ab]\.[0-9]+$/';
        if (! preg_match($pattern, $username)) {
            throw new InvalidArgumentException('Invalid username.');
        }

        return DB::transaction(function () use ($username, $force, $workload) {
            Profile::query()->insertOrIgnore([
                'username' => $username,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $profile = Profile::query()
                ->where('username', $username)
                ->lockForUpdate()
                ->firstOrFail();

            if ($profile->refresh_pending_at !== null || $profile->refresh_token !== null) {
                return null;
            }

            $suspended = $profile->failure_reason !== null && $profile->next_refresh_at === null;
            if (! $force && ($suspended || $profile->next_refresh_at?->isFuture())) {
                return null;
            }

            $token = (string) Str::uuid();

            $profile->update([
                'refresh_token' => $token,
                'next_refresh_at' => null,
                'refresh_pending_at' => now(),
            ]);

            RefreshProfileJob::dispatch($profile->id, $token, $workload)
                ->afterCommit();

            return $profile;
        });
    }

    public function dispatchDue(): void
    {
        $cutoff = now()->subMinutes(self::RecoveryMinutes);
        // Give the existing FIFO backlog a chance to drain before replaying missing work.
        $oldest = Queue::connection()->creationTimeOfOldestPendingJob('profiles');
        if ($oldest !== null && $oldest <= $cutoff->timestamp) {
            $cutoff = $cutoff->setTimestamp($oldest)->subSecond();
        }

        Profile::query()
            ->select(['id', 'username', 'refresh_pending_at'])
            ->where('username', 'not like', 'incident:%')
            ->where(function ($query) {
                $query->whereNull('failure_reason')->orWhereNotNull('next_refresh_at')->orWhereNotNull('refresh_token');
            })
            ->where(function ($query) {
                $query->whereNull('next_refresh_at')
                    ->orWhere('next_refresh_at', '<=', now());
            })
            ->where(function ($query) use ($cutoff) {
                $query->whereNull('refresh_pending_at')
                    ->orWhere('refresh_pending_at', '<=', $cutoff);
            })
            ->chunkById(100, function ($profiles) use ($cutoff) {
                foreach ($profiles as $profile) {
                    if ($profile->refresh_pending_at === null) {
                        $this->request($profile->username);
                    } else {
                        $this->recover($profile->id, $cutoff);
                    }
                }
            });
    }

    private function recover(int $profileId, Carbon $cutoff): void
    {
        DB::transaction(function () use ($profileId, $cutoff): void {
            $profile = Profile::query()->whereKey($profileId)
                ->where('refresh_pending_at', '<=', $cutoff)
                ->whereNotNull('refresh_token')
                ->lockForUpdate()->first();

            if ($profile === null || $profile->next_refresh_at?->gt($cutoff)) {
                return;
            }

            $profile->update(['refresh_pending_at' => now()]);
            RefreshProfileJob::dispatch($profileId, $profile->refresh_token)->afterCommit();
            Log::notice('profile.refresh.requeued', ['profile_id' => $profileId]);
        });
    }
}
