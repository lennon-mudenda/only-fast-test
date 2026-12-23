<?php

namespace App\Services\OnlyFans\Repositories;

use App\Events\ProfileRefreshFinished;
use App\Models\Profile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

class ProfileRepository
{
    public function beginAttempt(int $profileId, string $token): ?Profile
    {
        $updated = Profile::query()
            ->whereKey($profileId)
            ->where('refresh_token', $token)
            ->where(function ($query) {
                $query->whereNull('next_refresh_at')->orWhere('next_refresh_at', '<=', now());
            })
            ->update([
                'last_attempt_at' => now(),
                'refresh_pending_at' => now(),
            ]);

        if ($updated === 0) {
            return null;
        }

        return Profile::query()
            ->whereKey($profileId)
            ->where('refresh_token', $token)
            ->first();
    }

    public function defer(
        int $profileId,
        string $token,
        int $seconds,
    ): void {
        Profile::query()->whereKey($profileId)->where('refresh_token', $token)->update([
            'next_refresh_at' => now()->addSeconds($seconds),
        ]);
    }

    /** @param array{external_id?: int, username?: string, name?: mixed, likes: int, revision: int|null, profile_data: array<string, mixed>} $data */
    public function save(
        int $profileId,
        string $token,
        array $data,
    ): string {
        return DB::transaction(function () use ($profileId, $token, $data) {
            $profile = Profile::query()
                ->lockForUpdate()
                ->findOrFail($profileId);

            if ($profile->refresh_token !== $token) {
                return 'superseded';
            }

            if (
                isset($data['username']) &&
                strtolower($data['username']) !== $profile->username
            ) {
                throw new UnexpectedValueException(
                    'Response username does not match the requested profile.'
                );
            }

            if (
                $profile->external_id !== null &&
                isset($data['external_id']) &&
                (string) $profile->external_id !== (string) $data['external_id']
            ) {
                throw new UnexpectedValueException('Profile ID mismatch.');
            }

            $revision = $data['revision'];

            if ($profile->revision !== null && $revision === null) {
                throw new UnexpectedValueException(
                    'Cannot replace versioned data with an unversioned response.'
                );
            }

            if (
                $revision !== null &&
                $profile->revision !== null &&
                $revision < $profile->revision
            ) {
                return 'stale';
            }

            if (
                $revision !== null &&
                $profile->revision !== null &&
                $revision === $profile->revision
            ) {
                $profile->update([
                    'refresh_token' => null,
                    'refresh_pending_at' => null,
                    'next_refresh_at' => $this->nextRefresh($profile->likes),
                    'last_success_at' => now(),
                    'failure_reason' => null,
                ]);

                ProfileRefreshFinished::dispatch($profileId, 'unchanged');

                return 'unchanged';
            }

            $profile->update(array_merge($data, [
                'last_success_at' => now(),
                'next_refresh_at' => $this->nextRefresh($data['likes']),
                'refresh_pending_at' => null,
                'refresh_token' => null,
                'failure_reason' => null,
            ]));

            ProfileRefreshFinished::dispatch($profileId, 'updated');

            return 'updated';
        });
    }

    public function recordFailure(
        int $profileId,
        string $token,
        string $reason,
        bool $suspend = false,
    ): void {
        $updated = Profile::query()
            ->whereKey($profileId)
            ->where('refresh_token', $token)
            ->update([
                'last_failed_at' => now(),
                'failure_reason' => $reason,
                'refresh_pending_at' => null,
                'refresh_token' => null,
                'next_refresh_at' => $suspend ? null : now()->addMinutes(15),
            ]);

        if ($updated === 1) {
            ProfileRefreshFinished::dispatch($profileId, 'failed', $reason);
        }
    }

    private function nextRefresh(int $likes): Carbon
    {
        return $likes > 100_000
            ? now()->addHours(24)
            : now()->addHours(72);
    }
}
