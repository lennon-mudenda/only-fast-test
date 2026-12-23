<?php

use App\Events\ProfileRefreshFinished;
use App\Jobs\RefreshProfileJob;
use App\Services\OnlyFans\Repositories\ProfileRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

it('queues unique profiles and reports committed results to the submitting browser', function () {
    Bus::fake();
    Event::fake([ProfileRefreshFinished::class]);
    $this->withoutVite()->get('/')->assertOk()->assertSee('csrf-token');
    $this->postJson('/refreshes', ['profiles' => ['@Alice', 'https://onlyfans.com/alice/', 'bob']])
        ->assertAccepted()->assertJsonPath('queued', ['alice', 'bob']);
    $this->postJson('/refreshes', ['profiles' => ['alice']])->assertJsonPath('pending', ['alice']);
    Bus::assertDispatchedTimes(RefreshProfileJob::class, 2);
    $this->getJson('/refreshes')->assertJsonPath('0.status', 'Queued');
    [$alice, $bob] = Bus::dispatched(RefreshProfileJob::class)->all();
    $repository = app(ProfileRepository::class);
    $repository->beginAttempt($alice->profileId, $alice->token);
    $this->getJson('/refreshes')->assertJsonPath('0.status', 'Processing');
    $repository->defer($alice->profileId, $alice->token, 60);
    $this->getJson('/refreshes')->assertJsonPath('0.status', 'Retrying');
    $repository->save($alice->profileId, $alice->token, ['likes' => 0, 'revision' => 1, 'profile_data' => []]);
    $repository->recordFailure($bob->profileId, $bob->token, 'permanent_http_402', true);
    $repository->recordFailure($bob->profileId, $bob->token, 'job_failed');
    Event::assertDispatchedTimes(ProfileRefreshFinished::class, 2);
    $this->getJson('/refreshes')->assertJsonPath('0.status', 'Refreshed')->assertJsonPath('0.likes', 0)
        ->assertJsonPath('1.status', 'Failed')->assertJsonPath('1.reason', 'permanent_http_402')
        ->assertJsonMissingPath('0.refresh_token')->assertJsonMissingPath('0.profile_data');
    $this->flushSession();
    $this->getJson('/refreshes')->assertExactJson([]);
});

it('rejects invalid batches before any job is submitted', function () {
    Bus::fake();
    foreach ([[], ['alice', 'https://example.org/bob'], array_fill(0, 11, 'user')] as $batch) {
        $this->postJson('/refreshes', ['profiles' => $batch])->assertUnprocessable();
    }
    Bus::assertNothingDispatched();
});
