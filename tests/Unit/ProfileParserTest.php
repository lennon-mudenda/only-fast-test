<?php

namespace Tests\Unit;

use App\Services\OnlyFans\Parsers\ProfileParser;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class ProfileParserTest extends TestCase
{
    public function test_it_parses_the_live_shape(): void
    {
        $data = (new ProfileParser)->parse($this->fixture('live'));

        self::assertSame(123456, $data['external_id']);
        self::assertSame('sample_creator', $data['username']);
        self::assertSame(120000, $data['likes']);
        self::assertNull($data['revision']);
        self::assertSame(723, $data['profile_data']['photosCount']);
    }

    public function test_it_accepts_both_versioned_shapes_and_zero(): void
    {
        $parser = new ProfileParser;

        foreach ([
            ['old', 120000, 10],
            ['new', 121000, 11],
            ['zero', 0, 12],
        ] as [$fixture, $likes, $revision]) {
            $data = $parser->parse($this->fixture($fixture));

            self::assertSame($likes, $data['likes']);
            self::assertSame($revision, $data['revision']);
        }
    }

    public function test_missing_likes_is_invalid(): void
    {
        $this->expectException(UnexpectedValueException::class);

        (new ProfileParser)->parse($this->fixture('missing-likes'));
    }

    public function test_negative_and_non_integer_likes_are_invalid(): void
    {
        foreach ([-1, 'invalid', null, 1.5] as $likes) {
            try {
                (new ProfileParser)->parse(['likes' => $likes, 'revision' => 12]);
                self::fail('Invalid likes were accepted.');
            } catch (UnexpectedValueException) {
                self::assertTrue(true);
            }
        }
    }

    private function fixture(string $name): array
    {
        return json_decode(
            file_get_contents(__DIR__."/../Fixtures/OnlyFans/{$name}.json"),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }
}
