<?php

namespace App\Services\OnlyFans\Simulation;

use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;

class IncidentWorkload
{
    public function __construct(
        public string $account,
        public bool $shared,
        public float $queuedAt,
    ) {}

    public function queue(): string
    {
        return $this->shared ? 'incident-shared' : 'incident-'.$this->account;
    }

    public function fetch(string $username, int $attempt): array
    {
        $limited = $this->account === 'a' && $attempt === 1;
        Cache::put("incident:$username:attempts", $attempt, 300);
        if ($attempt === 1) {
            Cache::put("incident:$username:wait", microtime(true) - $this->queuedAt, 300);
        }

        if ($limited) {
            usleep(300_000);
            (new Response(new PsrResponse(429)))->throw();
        }

        return json_decode(file_get_contents(base_path('tests/Fixtures/OnlyFans/new.json')), true, flags: JSON_THROW_ON_ERROR);
    }
}
