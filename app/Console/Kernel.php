<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        if (config('direccion_comercial.fiscal_schedule')) {
            $schedule->command('direccion-comercial:completar-fiscal --limite=20')->everyFiveMinutes();
        }
        $schedule->command('facturas:recuperar-inciertas')->everyMinute()->withoutOverlapping(10)->runInBackground();
        $schedule->command('facturas:consolidar-tarjetas')->everyMinute()->withoutOverlapping(10)->runInBackground();
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
