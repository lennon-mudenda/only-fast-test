<?php

namespace App\Services\OnlyFans\Clients;

use App\Services\OnlyFans\Exceptions\MissingFansApiKey;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use UnexpectedValueException;

class FansApiClient
{
    /**
     * @return array<string, mixed>
     *
     * @throws MissingFansApiKey
     * @throws UnexpectedValueException
     * @throws RequestException
     * @throws ConnectionException
     */
    public function fetch(string $username): array
    {
        $key = config('services.fansapi.key');
        if (! is_string($key) || trim($key) === '') {
            throw new MissingFansApiKey('Missing FANSAPI_KEY.');
        }

        $response = Http::baseUrl(config('services.fansapi.url'))
            ->withToken($key)
            ->acceptJson()
            ->connectTimeout(3)
            ->timeout(10)
            ->get('/profiles/'.rawurlencode($username))
            ->throw();

        $data = $response->json();
        if (is_array($data) && array_key_exists('data', $data)) {
            $data = $data['data'];
        }

        if (! is_array($data)) {
            throw new UnexpectedValueException(
                'FansAPI returned an invalid JSON response.'
            );
        }

        return $data;
    }
}
