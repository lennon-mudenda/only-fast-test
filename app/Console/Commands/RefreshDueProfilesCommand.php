<?php

namespace App\Console\Commands;

use App\Services\OnlyFans\ProfileRefreshService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('profiles:refresh-due')]
#[Description('Queue profiles due for refresh')]
class RefreshDueProfilesCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(ProfileRefreshService $service): int
    {
        $service->dispatchDue();

        $this->info('Due profile refreshes have been queued.');

        return self::SUCCESS;
    }
}
