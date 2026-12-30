<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

// The billing run is idempotent, so running it more often than daily is safe;
// withoutOverlapping/onOneServer only save duplicate work.
Schedule::command('billing:run')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->onOneServer();

// Safety net for dunning retries whose delayed job was lost.
Schedule::command('billing:retry-due')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();
