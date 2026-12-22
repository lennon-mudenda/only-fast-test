<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Services\OnlyFans\ProfileParser;
use App\Services\OnlyFans\ProfileRepository;
use App\Services\OnlyFans\OnlyFansClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\MockOnlyFansService;
use Tests\TestCase;

class ProfileRefreshTest extends TestCase
{
    // Run against an already migrated, dedicated PostgreSQL test database.
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.onlyfans.url' => 'https://onlyfans.test/api',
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
