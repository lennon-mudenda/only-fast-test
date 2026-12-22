<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

class MockOnlyFansService
{
    /**
     * A deterministic fake upstream. Cache state can be shared by Horizon
     * workers when the local mock route uses the Redis cache store.
     *
     * @return array{status: int, body: array|string, headers: array}
     */
    public function respond(string $username): array
    {
        // Account A gets three 429s in total, then recovers.
        if (str_starts_with($username, 'account_a_profile_')) {
            $attempt = $this->increment('account_a');
            if ($attempt <= 3) {
                return $this->reply(429, ['error' => 'rate_limited']);
            }

            return $this->reply(200, $this->fixture('new'));
        }

        // Account B stays healthy throughout the workload.
        if (str_starts_with($username, 'account_b_profile_')) {
            return $this->reply(200, $this->fixture('new'));
        }

        return match ($username) {
            'old_profile' => $this->reply(200, $this->fixture('old')),
            'new_profile' => $this->reply(200, $this->fixture('new')),
            'invalid_profile' => $this->reply(200, $this->fixture('missing-likes')),
            'rate_limited_profile' => $this->increment($username) <= 2
                ? $this->reply(429, ['error' => 'rate_limited'])
                : $this->reply(200, $this->fixture('new')),
            'server_error_profile' => $this->increment($username) === 1
                ? $this->reply(500, '')
                : $this->reply(200, $this->fixture('new')),
            'not_found_profile' => $this->reply(404, ['error' => 'not_found']),
            default => $this->reply(200, array_merge($this->fixture('live'), [
                'username' => $username,
                'id' => 1 + (int) sprintf('%u', crc32($username)),
            ])),
        };
    }

    public function reset(): void
    {
        foreach (['account_a', 'rate_limited_profile', 'server_error_profile'] as $key) {
            Cache::forget($this->key($key));
        }
    }

    private function increment(string $key): int
    {
        // add is atomic on Redis. A short TTL also expires abandoned runs.
        Cache::add($this->key($key), 0, 3600);

        return (int) Cache::increment($this->key($key));
    }

    private function key(string $key): string
    {
        return 'onlyfans_exam_mock:' . $key;
    }

    private function fixture(string $name): array
    {
        $path = base_path("tests/Fixtures/OnlyFans/{$name}.json");
        $data = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($data)) {
            throw new InvalidArgumentException('Invalid mock fixture.');
        }

        return $data;
    }

    private function reply(int $status, array|string $body): array
    {
        return ['status' => $status, 'body' => $body, 'headers' => []];
    }
}
