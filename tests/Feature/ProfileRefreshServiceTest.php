<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Services\OnlyFans\ProfileRefreshService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class ProfileRefreshServiceTest extends TestCase
{
    use DatabaseTransactions;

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
}
