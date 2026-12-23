<?php

namespace App\Services\OnlyFans\Parsers;

use UnexpectedValueException;

class ProfileParser
{
    /**
     * @param  array<string, mixed>  $data
     * @return array{external_id?: int, username?: string, name?: mixed, likes: int, revision: int|null, profile_data: array<string, mixed>}
     */
    public function parse(array $data): array
    {
        if (array_key_exists('reactedCount', $data) || array_key_exists('favoritedCount', $data)) {
            return $this->parseLive($data);
        }

        return $this->parseVersioned($data);
    }

    private function parseLive(array $data): array
    {
        $id = $data['id'] ?? null;
        $username = $data['username'] ?? null;

        if (! is_int($id) || $id <= 0) {
            throw new UnexpectedValueException('Invalid profile ID.');
        }

        if (! is_string($username) || trim($username) === '') {
            throw new UnexpectedValueException('Invalid username.');
        }

        return [
            'external_id' => $id,
            'username' => $username,
            'name' => $data['name'] ?? null,
            'likes' => $this->validateLikes(array_key_exists('reactedCount', $data) ? $data['reactedCount'] : $data['favoritedCount']),
            'revision' => null,
            'profile_data' => $data,
        ];
    }

    private function parseVersioned(array $data): array
    {
        $profile = $data['profile'] ?? $data;

        if (! is_array($profile)) {
            throw new UnexpectedValueException('Invalid profile structure.');
        }

        $revision = $data['revision'] ?? null;

        if (! is_int($revision) || $revision < 0) {
            throw new UnexpectedValueException('Invalid profile revision.');
        }

        return [
            'likes' => $this->validateLikes($profile['likes'] ?? null),
            'revision' => $revision,
            'profile_data' => $data,
        ];
    }

    private function validateLikes(mixed $likes): int
    {
        if (! is_int($likes) || $likes < 0) {
            throw new UnexpectedValueException(
                'Likes must be a non-negative integer.'
            );
        }

        return $likes;
    }
}
