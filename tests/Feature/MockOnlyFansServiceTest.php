<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Tests\Support\MockOnlyFansService;
use Tests\TestCase;

class MockOnlyFansServiceTest extends TestCase
{
    public function test_one_account_is_limited_while_another_remains_healthy(): void
    {
        config(['cache.default' => 'array']);
        Cache::store('array')->flush();
        $mock = new MockOnlyFansService;
        $mock->reset();

        self::assertSame(429, $mock->respond('account_a_profile_1')['status']);
        self::assertSame(200, $mock->respond('account_b_profile_1')['status']);
        self::assertSame(429, $mock->respond('account_a_profile_2')['status']);
        self::assertSame(200, $mock->respond('account_b_profile_2')['status']);
        self::assertSame(429, $mock->respond('account_a_profile_3')['status']);
        self::assertSame(200, $mock->respond('account_a_profile_1')['status']);

        $mock->reset();
        self::assertSame(429, $mock->respond('account_a_profile_1')['status']);
        $mock->reset();
    }

    public function test_server_error_has_an_empty_body_and_then_recovers(): void
    {
        config(['cache.default' => 'array']);
        Cache::store('array')->flush();
        $mock = new MockOnlyFansService;

        $reply = $mock->respond('server_error_profile');
        self::assertSame(500, $reply['status']);
        self::assertSame('', $reply['body']);
        self::assertSame(200, $mock->respond('server_error_profile')['status']);
        $mock->reset();
    }
}
