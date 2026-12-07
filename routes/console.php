<?php

use App\Console\Commands\PollShipmentTracking;
use App\Models\User;
use App\Services\NotificationDispatchService;
use App\Services\RecurringReminderEligibilityService;
use Illuminate\Console\Scheduling\Schedule as ConsoleSchedule;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

app()->afterResolving(ConsoleSchedule::class, static function (ConsoleSchedule $schedule): void {
    PollShipmentTracking::registerSchedule($schedule);
});

if (app()->resolved(ConsoleSchedule::class)) {
    PollShipmentTracking::registerSchedule(app(ConsoleSchedule::class));
}

// Reminder H-1 donasi rutin
Schedule::call(function () {
    $reminderService = app(RecurringReminderEligibilityService::class);
    $notifications = app(NotificationDispatchService::class);

    foreach ($reminderService->candidatesForH1(now()->utc()) as $candidate) {
        $user = User::find($candidate['donor_id']);

        if (!$user || !filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            continue;
        }

        // Cek preferensi reminder
        $preferensi = DB::table('notification_preferences')
            ->where('user_id', $user->id)
            ->first();

        if ($preferensi && !$preferensi->email_reminder_rutin) {
            continue;
        }

        // Catat dan masukkan ke Queue
        $notifications->enqueue(
            $candidate['reminder_identity'],
            'recurring_reminder',
            $candidate['donor_id'],
            $candidate
        );
    }
})->dailyAt('09:00')->timezone('Asia/Jakarta');


// Recovery notifikasi
Schedule::call(function () {
    $service = app(NotificationDispatchService::class);

    $service->markStaleProcessing();
    $service->recoverPending();
})
    ->name('notification-recovery')
    ->everyFiveMinutes()
    ->withoutOverlapping();
