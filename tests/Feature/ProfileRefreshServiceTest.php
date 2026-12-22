<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Services\OnlyFans\ProfileRefreshService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class ProfileRefreshServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_pending_refresh_is_not_dispatched_twice(): void
    {
        Bus::fake([RefreshProfileJob::class]);
        $service = app(ProfileRefreshService::class);

        $first = $service->request('sample_creator', force: true);
        $second = $service->request('sample_creator', force: true);

        self::assertNotNull($first);
        self::assertNull($second);
        self::assertSame(1, Profile::where('username', 'sample_creator')->count());
        Bus::assertDispatchedTimes(RefreshProfileJob::class, 1);
    }

    public function test_a_profile_that_is_not_due_is_skipped(): void
    {
        Bus::fake([RefreshProfileJob::class]);
        Profile::create([
            'username' => 'sample_creator',
            'next_refresh_at' => now()->addDay(),
        ]);

        self::assertNull(app(ProfileRefreshService::class)->request('sample_creator'));
        Bus::assertNothingDispatched();
    }

    public function test_invalid_username_is_rejected_before_dispatch(): void
    {
        Bus::fake();
        $this->artisan('profiles:refresh invalid!')->assertFailed();
        Bus::assertNothingDispatched();
    }

    public function test_due_command_skips_pending_simulation_profiles(): void
    {
        Bus::fake();
        Profile::create(['username' => 'due_creator']);
        $this->artisan('incident:simulate --count=1')->assertSuccessful();
        Bus::assertDispatchedTimes(RefreshProfileJob::class, 2);
        foreach (['a', 'b'] as $account) {
            Bus::assertDispatched(RefreshProfileJob::class, fn (RefreshProfileJob $job): bool => $job->workload?->account === $account && $job->queue === 'incident-'.$account);
        }
        $this->artisan('profiles:refresh-due')->assertSuccessful();
        Bus::assertDispatchedTimes(RefreshProfileJob::class, 3);
    }

    public function test_shared_baseline_uses_one_queue_and_never_reschedules_fixture_rows(): void
    {
        Bus::fake();
        $this->artisan('incident:simulate --shared --count=1')->assertSuccessful();
        Bus::assertDispatchedTimes(RefreshProfileJob::class, 2);
        Bus::assertNotDispatched(RefreshProfileJob::class, fn (RefreshProfileJob $job): bool => $job->queue !== 'incident-shared');
        Profile::query()->update(['refresh_pending_at' => null, 'refresh_token' => null]);
        $this->artisan('profiles:refresh-due')->assertSuccessful();
        Bus::assertDispatchedTimes(RefreshProfileJob::class, 2);
    }
}
