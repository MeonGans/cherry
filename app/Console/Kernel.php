<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        if (config('stars.enabled')) {
            $schedule->call(fn () => app(\App\Services\Stars\Scheduling\StarsTick::class)->run())
                ->name('stars:tick')->timezone(\App\Services\Stars\StarsClock::kyiv())->everyMinute()->withoutOverlapping(5);
        }
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
