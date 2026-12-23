<?php

namespace App\Console\Commands;

use App\Models\Profile;
use App\Services\OnlyFans\ProfileRefreshService;
use App\Services\OnlyFans\Simulation\IncidentWorkload;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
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

        $queues = $this->option('shared') ? ['incident-shared'] : ['incident-a', 'incident-b'];
        $peakAge = 0;
        $firstHealthy = null;
        do {
            foreach ($queues as $queue) {
                $oldest = Queue::connection()->creationTimeOfOldestPendingJob($queue);
                if ($oldest !== null) {
                    $peakAge = max($peakAge, now()->timestamp - $oldest);
                }
            }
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
        $peak = collect($names)->max(fn (string $name): int => (int) Cache::get("incident:$name:peak"));
        foreach (['a', 'b'] as $account) {
            $prefix = "$run.$account.";
            $success = $accepted->filter(fn (string $name): bool => str_starts_with($name, $prefix))->count();
            $failed = Profile::where('username', 'like', $prefix.'%')->whereNotNull('failure_reason')->count();
            $pending = $count - $success - $failed;
            $this->line("account=$account success=$success failed=$failed outstanding=$pending");
        }
        $this->line(sprintf('success=%d attempts=%d ratio=%s max_initial_wait=%.3fs peak_oldest_ready_age=%ds first_B=%s elapsed=%.3fs worker_peak=%.1fMiB',
            $accepted->count(), $attempts, $accepted->isEmpty() ? 'n/a' : number_format($attempts / $accepted->count(), 2),
            $wait, $peakAge, $firstHealthy === null ? 'n/a' : sprintf('%.3fs', $firstHealthy), $elapsed, $peak / 1048576));

        return $accepted->count() === count($names) ? self::SUCCESS : self::FAILURE;
    }
}
