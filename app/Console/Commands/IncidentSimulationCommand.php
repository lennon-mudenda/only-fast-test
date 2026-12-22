<?php

namespace App\Console\Commands;

use App\Models\Profile;
use App\Services\OnlyFans\ProfileRefreshService;
use App\Services\OnlyFans\Simulation\IncidentWorkload;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

#[Signature('incident:simulate {--count=4 : Profiles per account} {--shared} {--wait}')]
#[Description('Queue a repeatable incident workload')]
class IncidentSimulationCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(ProfileRefreshService $service): int
    {
        $count = max(1, min(100, (int) $this->option('count')));

        if (! app()->environment('local', 'testing')) {
            return self::FAILURE;
        }

        $run = 'incident:'.Str::lower(Str::random(10));
        $start = microtime(true);
        $names = [];
        foreach (['a', 'b'] as $account) {
            for ($i = 1; $i <= $count; $i++) {
                $username = "$run.$account.$i";
                $names[] = $username;
                $service->request($username, true, new IncidentWorkload($account, $this->option('shared'), microtime(true)));
            }
        }

        $this->info("Queued $run");
        if (! $this->option('wait')) {
            return self::SUCCESS;
        }

        $firstHealthy = null;
        do {
            usleep(100_000);
            $accepted = Profile::whereIn('username', $names)->where('revision', 11)->where('likes', 121000)
                ->whereNotNull('last_success_at')->whereNull('refresh_token')->pluck('username');
            $elapsed = microtime(true) - $start;
            if ($accepted->contains(fn (string $name): bool => str_starts_with($name, "$run.b."))) {
                $firstHealthy ??= $elapsed;
            }
        } while ($accepted->count() < count($names) && $elapsed < 45);

        $attempts = collect($names)->sum(fn (string $name): int => (int) Cache::get("incident:$name:attempts"));
        $wait = collect($names)->max(fn (string $name): float => (float) Cache::get("incident:$name:wait"));
        $this->line(sprintf('success=%d attempts=%d ratio=%.2f max_initial_wait=%.3fs first_B=%.3fs elapsed=%.3fs',
            $accepted->count(), $attempts, $attempts / max(1, $accepted->count()), $wait, $firstHealthy, $elapsed));

        return $accepted->count() === count($names) ? self::SUCCESS : self::FAILURE;
    }
}
