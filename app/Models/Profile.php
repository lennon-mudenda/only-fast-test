<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Searchable;

#[Fillable(
    [
        'external_id', 'username', 'name', 'likes', 'revision', 'profile_data',
        'last_attempt_at', 'last_success_at', 'last_failed_at', 'failure_reason',
        'next_refresh_at', 'refresh_pending_at', 'refresh_token',
    ]
)]
class Profile extends Model
{
    use Searchable;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'profile_data' => 'array',
            'external_id' => 'integer',
            'likes' => 'integer',
            'revision' => 'integer',
            'last_attempt_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failed_at' => 'datetime',
            'next_refresh_at' => 'datetime',
            'refresh_pending_at' => 'datetime',
        ];
    }

    /** @return array{username: string, name: string|null} */
    public function toSearchableArray(): array
    {
        return [
            'username' => $this->username,
            'name' => $this->name,
        ];
    }
}
