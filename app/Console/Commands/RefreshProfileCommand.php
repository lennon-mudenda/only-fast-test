<?php

namespace App\Console\Commands;

use App\Services\OnlyFans\ProfileRefreshService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Signature('profiles:refresh {username : OnlyFans username} {--force : Ignore the next refresh date}')]
#[Description('Queue a profile refresh')]
class RefreshProfileCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(ProfileRefreshService $service): int
    {
        try {
            $profile = $service->request(
                username: $this->argument('username'),
                force: (bool) $this->option('force'),
            );
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($profile === null) {
            $this->warn(
                'Refresh skipped. The profile is pending, suspended or not due yet.'
            );

            return self::SUCCESS;
        }

        $this->info("Refresh queued for @{$profile->username}.");

        return self::SUCCESS;
    }
}
