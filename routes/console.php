<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('profiles:refresh-due')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();
