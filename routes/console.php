<?php

use App\Jobs\SyncMarketDataJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new SyncMarketDataJob)->dailyAt('02:00');

// Intraday prices from EU open until US close; the nightly run catches final closes.
// timezone() comes first because between() reads it when it is called.
Schedule::job(new SyncMarketDataJob(pricesOnly: true))->timezone('Europe/Amsterdam')
    ->everyFifteenMinutes()->weekdays()->between('9:00', '22:00');
