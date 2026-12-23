<?php

namespace App\Http\Controllers;

use App\Models\Profile;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Services\OnlyFans\ProfileRefreshService;

class ProfileQueueController extends Controller
{
    public function store(Request $request, ProfileRefreshService $service): JsonResponse
    {
        $input = $request->validate([
            'profiles' => ['required', 'array', 'list', 'min:1', 'max:10'],
            'profiles.*' => ['required', 'string', 'max:150', 'regex:~^(?:@|(?:https?://)?(?:www\.)?onlyfans\.com/)?[a-z0-9_][a-z0-9_.]{0,99}/?$~iD'],
        ]);
        $names = collect($input['profiles'])->map(fn (string $value): string => strtolower(ltrim(basename($value), '@')))->unique()->values();

        $request->session()->put('refreshes', $names->concat($request->session()->get('refreshes', []))
            ->unique()->take(50)->values()->all());

        $queued = $names->filter(fn (string $name): bool => $service->request($name, force: true) !== null);

        return response()->json(['queued' => $queued->values(), 'pending' => $names->diff($queued)->values()], 202);
    }

    public function index(Request $request): JsonResponse
    {
        $names = $request->session()->get('refreshes', []);
        $profiles = Profile::query()->whereIn('username', $names)
            ->get(['username', 'likes', 'last_attempt_at', 'last_success_at', 'refresh_pending_at', 'next_refresh_at', 'failure_reason', 'updated_at'])
            ->keyBy('username');

        return response()->json(collect($names)->map(function (string $name) use ($profiles): ?array {
            $profile = $profiles->get($name);
            if (! $profile) {
                return null;
            }

            $status = match (true) {
                $profile->refresh_pending_at && $profile->next_refresh_at?->isFuture() => 'Retrying',
                $profile->refresh_pending_at && $profile->last_attempt_at?->gte($profile->refresh_pending_at) => 'Processing',
                $profile->refresh_pending_at !== null => 'Queued',
                $profile->failure_reason !== null => 'Failed',
                $profile->last_success_at !== null => 'Refreshed',
                default => 'Waiting',
            };

            return [
                'username' => $name,
                'status' => $status,
                'likes' => $profile->likes,
                'reason' => $status === 'Failed' ? $profile->failure_reason : null,
                'updated' => $profile->updated_at,
            ];
        })->filter()->values())->header('Cache-Control', 'no-store');
    }
}
