<?php

namespace App\Services\OnlyFans;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Services\OnlyFans\Simulation\IncidentWorkload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ProfileRefreshService
{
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

            if (
                $profile->refresh_pending_at !== null &&
                $profile->refresh_pending_at->gt(now()->subMinutes(15))
            ) {
                return null;
            }

            if (
                ! $force &&
                $profile->next_refresh_at !== null &&
                $profile->next_refresh_at->isFuture()
            ) {
                return null;
            }

            $token = (string) Str::uuid();

            $profile->update([
                'refresh_token' => $token,
                'refresh_pending_at' => now(),
            ]);

            RefreshProfileJob::dispatch($profile->id, $token, $workload)
                ->afterCommit();

            return $profile;
        });
    }

    public function dispatchDue(): void
    {
        Profile::query()
            ->select(['id', 'username'])
            ->where('username', 'not like', 'incident:%')
            ->where(function ($query) {
                $query->whereNull('next_refresh_at')
                    ->orWhere('next_refresh_at', '<=', now());
            })
            ->where(function ($query) {
                $query->whereNull('refresh_pending_at')
                    ->orWhere('refresh_pending_at', '<=', now()->subMinutes(15));
            })
            ->chunkById(100, function ($profiles) {
                foreach ($profiles as $profile) {
                    $this->request($profile->username);
                }
            });
    }
}
