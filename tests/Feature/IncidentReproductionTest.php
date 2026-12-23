<?php

namespace Tests\Feature;

use App\Services\OnlyFans\Parsers\ProfileParser;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IncidentReproductionTest extends TestCase
{
    public function test_the_broken_handler_turns_a_valid_nested_count_into_zero(): void
    {
        $response = json_decode(
            file_get_contents(base_path('tests/Fixtures/OnlyFans/new.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        // Reproduce the original bug without writing corrupted data.
        $brokenLikes = $response['likes'] ?? 0;

        self::assertSame(0, $brokenLikes);
        self::assertSame(121000, (new ProfileParser)->parse($response)['likes']);
    }

    public function test_broken_handler_reports_success_even_for_failed_and_stale_responses(): void
    {
        $this->freezeTime();
        $fixture = static fn (string $name): string => file_get_contents(base_path("tests/Fixtures/OnlyFans/$name.json"));
        $sequence = Http::fakeSequence()
            ->push($fixture('old'))
            ->push($fixture('new'))
            ->push('{"error":"rate_limited"}', 429)
            ->push('', 500)
            ->push($fixture('missing-likes'))
            ->push($fixture('zero'))
            ->push($fixture('old'));

        $stored = ['likes' => 120000, 'last_success_at' => now()->subDay()];
        foreach ([120000, 0, 0, 0, 0, 0, 120000] as $expected) {
            $previous = $stored['last_success_at'];
            $this->travel(1)->minute();
            $response = Http::get('https://incident.test/profile');
            $stored = ['likes' => $response->json('likes') ?? 0, 'last_success_at' => now()];
            self::assertSame($expected, $stored['likes']);
            self::assertTrue($stored['last_success_at']->gt($previous));
        }

        self::assertTrue($sequence->isEmpty());
    }
}
