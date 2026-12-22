<?php

namespace Tests\Feature;

use App\Services\OnlyFans\Parsers\ProfileParser;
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
}
