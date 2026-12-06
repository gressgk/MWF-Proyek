<?php

use App\Console\Commands\PollShipmentTracking;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

app()->afterResolving(Schedule::class, static function (Schedule $schedule): void {
    PollShipmentTracking::registerSchedule($schedule);
});

if (app()->resolved(Schedule::class)) {
    PollShipmentTracking::registerSchedule(app(Schedule::class));
}
