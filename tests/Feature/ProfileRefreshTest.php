<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Services\OnlyFans\Clients\OnlyFansClient;
use App\Services\OnlyFans\Exceptions\MissingFansApiKey;
use App\Services\OnlyFans\Parsers\ProfileParser;
use App\Services\OnlyFans\ProfileRefreshService;
use App\Services\OnlyFans\Repositories\ProfileRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\MockOnlyFansService;
use Tests\TestCase;

class ProfileRefreshTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.fansapi.url' => 'https://fansapi.test/api',
            'services.fansapi.key' => 'test-key',
            'cache.default' => 'array',
        ]);

        Cache::store('array')->flush();
        Http::preventStrayRequests();
    }

    public function test_changed_format_updates_the_last_valid_profile(): void
    {
        $profile = $this->claimedProfile();

        Http::fake(['*' => Http::response([
            'profile' => ['likes' => 121000],
            'revision' => 11,
        ])]);

        $job = (new RefreshProfileJob($profile->id, $profile->refresh_token))
            ->withFakeQueueInteractions();

        $this->runJob($job);

        $profile->refresh();
        self::assertSame(121000, $profile->likes);
        self::assertSame(11, $profile->revision);
        self::assertNotNull($profile->last_success_at);
        self::assertNull($profile->refresh_token);
        self::assertTrue($profile->next_refresh_at->between(
            now()->addHours(23),
            now()->addHours(25),
        ));
    }

    public function test_rate_limit_releases_job_and_preserves_valid_data(): void
    {
        $profile = $this->claimedProfile('rate_limited_profile');
        $mock = new MockOnlyFansService;

        Http::fake(function (Request $request) use ($mock) {
            $username = basename(parse_url($request->url(), PHP_URL_PATH));
            $reply = $mock->respond($username);

            return Http::response($reply['body'], $reply['status'], $reply['headers']);
        });

        $job = (new RefreshProfileJob($profile->id, $profile->refresh_token))
            ->withFakeQueueInteractions();

        $this->runJob($job);

        $job->assertReleased();
        $this->assertLastValidPreserved($profile);
        self::assertNotNull($profile->fresh()->last_attempt_at);
    }

    public function test_a_rate_limited_profile_can_recover(): void
    {
        $profile = $this->claimedProfile('rate_limited_profile');
        $mock = new MockOnlyFansService;

        Http::fake(function (Request $request) use ($mock) {
            $username = basename(parse_url($request->url(), PHP_URL_PATH));
            $reply = $mock->respond($username);

            return Http::response($reply['body'], $reply['status'], $reply['headers']);
        });

        for ($i = 0; $i < 2; $i++) {
            $job = (new RefreshProfileJob($profile->id, $profile->refresh_token))
                ->withFakeQueueInteractions();
            $this->runJob($job);
            $job->assertReleased();
            $this->assertLastValidPreserved($profile);
            $this->travelTo($profile->fresh()->next_refresh_at);
        }

        $this->runJob(new RefreshProfileJob($profile->id, $profile->refresh_token));

        self::assertSame(121000, $profile->fresh()->likes);
        self::assertSame(11, $profile->fresh()->revision);
        self::assertNotNull($profile->fresh()->last_success_at);
    }

    public function test_a_permanent_http_error_fails_without_overwriting_data(): void
    {
        $profile = $this->claimedProfile();
        Http::fake(['*' => Http::response('', 404)]);

        $job = (new RefreshProfileJob($profile->id, $profile->refresh_token))
            ->withFakeQueueInteractions();
        $this->runJob($job);

        $job->assertFailed();
        $this->assertLastValidPreserved($profile);
        self::assertSame('permanent_http_404', $profile->fresh()->failure_reason);
    }

    public function test_permanent_failures_require_explicit_reactivation(): void
    {
        Bus::fake();
        Http::fakeSequence()->push('', 401)->push('', 403)->push('', 404)->push(['profile' => []]);
        $service = app(ProfileRefreshService::class);
        foreach (['unauthorized', 'forbidden', 'missing', 'invalid'] as $name) {
            $profile = $this->claimedProfile($name);
            $job = (new RefreshProfileJob($profile->id, $profile->refresh_token))->withFakeQueueInteractions();
            $this->runJob($job);
            $job->assertFailed();
            $this->assertLastValidPreserved($profile);
            self::assertNull($profile->next_refresh_at);
        }

        $this->travel(4)->days();
        $service->dispatchDue();
        self::assertNull($service->request('missing'));
        Bus::assertNothingDispatched();
        self::assertNotNull($service->request('missing', force: true));
        Bus::assertDispatchedTimes(RefreshProfileJob::class, 1);
    }

    public function test_timeout_retries_stop_on_the_fifth_attempt(): void
    {
        Http::fake(['*' => Http::failedConnection('timeout')]);
        $profile = $this->claimedProfile();
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $job = (new RefreshProfileJob($profile->id, $profile->refresh_token))->withFakeQueueInteractions();
            $job->job->attempts = $attempt;
            $this->runJob($job);
            $this->assertLastValidPreserved($profile);
            if ($attempt < 5) {
                $job->assertReleased();
                $this->travelTo($profile->next_refresh_at);
            }
        }

        $job->assertFailed();
        $job->assertNotReleased();
        self::assertSame('connection_failed', $profile->failure_reason);
        self::assertNull($profile->refresh_token);
        self::assertTrue($profile->next_refresh_at->isFuture());
    }

    public function test_empty_500_releases_job_and_preserves_valid_data(): void
    {
        $profile = $this->claimedProfile();

        Http::fake(['*' => Http::response('', 500)]);

        $job = (new RefreshProfileJob($profile->id, $profile->refresh_token))
            ->withFakeQueueInteractions();

        $this->runJob($job);

        $job->assertReleased();
        $this->assertLastValidPreserved($profile);
    }

    public function test_malformed_response_fails_without_overwriting_data(): void
    {
        $profile = $this->claimedProfile();

        Http::fake(['*' => Http::response([
            'profile' => [],
            'revision' => 11,
        ])]);

        $job = (new RefreshProfileJob($profile->id, $profile->refresh_token))
            ->withFakeQueueInteractions();

        $this->runJob($job);

        $job->assertFailed();
        $this->assertLastValidPreserved($profile);
        self::assertNull($profile->fresh()->refresh_token);
        self::assertSame('invalid_profile_response', $profile->fresh()->failure_reason);
    }

    public function test_late_revision_cannot_overwrite_newer_data(): void
    {
        $profile = $this->claimedProfile();
        $repository = new ProfileRepository;
        $parser = new ProfileParser;

        $new = $parser->parse(['profile' => ['likes' => 121000], 'revision' => 11]);
        $old = $parser->parse(['likes' => 120000, 'revision' => 10]);

        self::assertSame('updated', $repository->save($profile->id, $profile->refresh_token, $new));

        // A subsequent claim lets us exercise the revision guard itself.
        $newToken = (string) Str::uuid();
        $profile->update(['refresh_token' => $newToken]);

        self::assertSame('stale', $repository->save($profile->id, $newToken, $old));
        self::assertSame(121000, $profile->fresh()->likes);
        self::assertSame(11, $profile->fresh()->revision);
    }

    public function test_replaying_completed_job_does_not_fetch_or_write_again(): void
    {
        $profile = $this->claimedProfile();
        $token = $profile->refresh_token;

        Http::fake(['*' => Http::response([
            'profile' => ['likes' => 121000],
            'revision' => 11,
        ])]);

        $this->runJob(new RefreshProfileJob($profile->id, $token));
        $successAt = $profile->fresh()->last_success_at->toISOString();

        $this->runJob(new RefreshProfileJob($profile->id, $token));

        Http::assertSentCount(1);
        self::assertSame($successAt, $profile->fresh()->last_success_at->toISOString());
        self::assertSame(121000, $profile->fresh()->likes);
        self::assertSame(1, Profile::where('username', $profile->username)->count());
    }

    public function test_exactly_one_hundred_thousand_likes_uses_seventy_two_hours(): void
    {
        $profile = $this->claimedProfile();
        $repository = new ProfileRepository;

        $repository->save($profile->id, $profile->refresh_token, [
            'likes' => 100000,
            'revision' => 11,
            'profile_data' => ['likes' => 100000, 'revision' => 11],
        ]);

        $profile->refresh();
        self::assertTrue($profile->next_refresh_at->between(
            now()->addHours(71),
            now()->addHours(73),
        ));
    }

    public function test_refresh_command_persists_the_complete_live_shaped_profile(): void
    {
        $this->freezeTime();
        $payload = json_decode(file_get_contents(base_path('tests/Fixtures/OnlyFans/madison420ivy.json')), true, flags: JSON_THROW_ON_ERROR);
        unset($payload['reactedCount']);
        Http::fake(['https://fansapi.test/api/profiles/madison420ivy' => Http::response([
            'data' => $payload,
            '_meta' => ['_credits' => ['used' => 1]],
        ])]);
        Bus::fake([RefreshProfileJob::class]);

        $this->artisan('profiles:refresh madison420ivy')->assertSuccessful();
        Bus::assertDispatched(RefreshProfileJob::class, function (RefreshProfileJob $job): bool {
            $this->runJob($job);

            return true;
        });

        $profile = Profile::where('username', 'madison420ivy')->sole();
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->hasHeader('Authorization', 'Bearer test-key'));
        self::assertSame($payload, $profile->profile_data);
        self::assertSame($payload['id'], $profile->external_id);
        self::assertSame($payload['name'], $profile->name);
        self::assertSame(617483, $profile->likes);
        self::assertNotNull($profile->last_success_at);
        self::assertTrue($profile->next_refresh_at->equalTo($profile->last_success_at->copy()->addHours(24)));
        self::assertNull($profile->refresh_token);
    }

    public function test_missing_fansapi_key_prevents_outbound_requests(): void
    {
        config(['services.fansapi.key' => null]);
        Http::fake();
        $this->expectException(MissingFansApiKey::class);
        $this->expectExceptionMessage('Missing FANSAPI_KEY.');
        try {
            app(OnlyFansClient::class)->fetch('sample_creator');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_mismatched_identity_preserves_the_previous_profile(): void
    {
        $profile = $this->claimedProfile();
        Http::fake(['*' => Http::response(['username' => 'another_creator', 'id' => 123, 'reactedCount' => 1])]);
        $job = (new RefreshProfileJob($profile->id, $profile->refresh_token))->withFakeQueueInteractions();
        $this->runJob($job);
        $job->assertFailed();
        $this->assertLastValidPreserved($profile);
    }

    public function test_duplicate_delivery_during_an_active_fetch_makes_one_request(): void
    {
        $profile = $this->claimedProfile();
        $job = new RefreshProfileJob($profile->id, $profile->refresh_token);
        $calls = 0;
        Http::fake(function () use ($job, &$calls) {
            if (++$calls === 1) {
                $this->runJob(clone $job);
            }

            return Http::response(['likes' => 121000, 'revision' => 11]);
        });

        $this->runJob($job);

        Http::assertSentCount(1);
        self::assertSame(11, $profile->fresh()->revision);
    }

    public function test_a_backlogged_job_still_owns_its_refresh_after_an_hour(): void
    {
        Bus::fake();
        $profile = $this->claimedProfile();
        $queuedAt = now()->timestamp;
        $this->travel(60)->minutes();
        Queue::shouldReceive('connection->creationTimeOfOldestPendingJob')->with('profiles')->andReturn($queuedAt);
        $service = app(ProfileRefreshService::class);
        $service->dispatchDue();
        self::assertNull($service->request($profile->username, true));
        Bus::assertNothingDispatched();

        Http::fake(['*' => Http::response(['likes' => 121000, 'revision' => 11])]);
        $this->runJob(new RefreshProfileJob($profile->id, $profile->refresh_token));
        self::assertSame(11, $profile->fresh()->revision);
    }

    public function test_an_abandoned_claim_is_requeued_once_and_either_copy_can_finish(): void
    {
        Bus::fake();
        $profile = $this->claimedProfile();
        $this->travel(16)->minutes();
        $service = app(ProfileRefreshService::class);
        $service->dispatchDue();
        $service->dispatchDue();
        Bus::assertDispatchedTimes(RefreshProfileJob::class, 1);
        $replay = Bus::dispatched(RefreshProfileJob::class)->sole();
        self::assertSame($profile->refresh_token, $replay->token);

        Http::fake(['*' => Http::response(['likes' => 121000, 'revision' => 11])]);
        $this->runJob($replay);
        $this->runJob(new RefreshProfileJob($profile->id, $profile->refresh_token));
        Http::assertSentCount(1);
        self::assertNull($profile->fresh()->refresh_token);
    }

    public function test_duplicate_jobs_and_scheduler_respect_a_long_retry_after(): void
    {
        Bus::fake();
        $profile = $this->claimedProfile();
        Http::fakeSequence()->push('', 429, ['Retry-After' => '1800'])
            ->push(['likes' => 121000, 'revision' => 11]);
        $job = new RefreshProfileJob($profile->id, $profile->refresh_token);
        $this->runJob((clone $job)->withFakeQueueInteractions());
        $this->travel(20)->minutes();
        app(ProfileRefreshService::class)->dispatchDue();
        Bus::assertNothingDispatched();
        $this->runJob(clone $job);
        Http::assertSentCount(1);
        $this->travel(11)->minutes();
        $this->runJob($job);
        self::assertSame(11, $profile->fresh()->revision);
    }

    private function claimedProfile(string $username = 'sample_creator'): Profile
    {
        return Profile::create([
            'username' => $username,
            'likes' => 120000,
            'revision' => 10,
            'profile_data' => ['likes' => 120000, 'revision' => 10],
            'last_success_at' => now()->subDay(),
            'refresh_token' => (string) Str::uuid(),
            'refresh_pending_at' => now(),
        ]);
    }

    private function assertLastValidPreserved(Profile $profile): void
    {
        $profile->refresh();

        self::assertSame(120000, $profile->likes);
        self::assertSame(10, $profile->revision);
        self::assertSame(120000, $profile->profile_data['likes']);
        self::assertTrue($profile->last_success_at->isBefore(now()->subHour()));
    }

    private function runJob(RefreshProfileJob $job): void
    {
        $job->handle(
            app(OnlyFansClient::class),
            app(ProfileParser::class),
            app(ProfileRepository::class),
        );
    }
}
