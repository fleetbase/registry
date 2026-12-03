<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Needs `php artisan schedule:run` every minute (or run the command itself from a scheduled task).
Schedule::command('registry:subscriptions-sync')->hourly()->withoutOverlapping()->when(fn () => filled(config('services.stripe.secret')));
