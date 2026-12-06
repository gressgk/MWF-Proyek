<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Gate;
use App\Models\Subscription;
use App\Policies\SubscriptionPolicy;
use App\Events\DonationPaymentVerified;
use App\Services\PaymentConfirmationListener;
use Illuminate\Support\Facades\Event;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Paginator::useBootstrapFive();
        Gate::policy(Subscription::class, SubscriptionPolicy::class);
        Event::listen(
            DonationPaymentVerified::class,
            [PaymentConfirmationListener::class, 'handle']
        );

        RateLimiter::for('shipping-locations', function (Request $request) {
            $perMinute = max(1, (int) config('services.rajaongkir.throttle.location_per_minute', 20));
            $user = function_exists('getAuthUser') ? getAuthUser() : $request->user();
            $key = $user ? 'user:' . $user->id : 'ip:' . $request->ip();

            return Limit::perMinute($perMinute)->by($key);
        });

        RateLimiter::for('shipping-quotes', function (Request $request) {
            $perMinute = max(1, (int) config('services.rajaongkir.throttle.quote_per_minute', 6));
            $user = function_exists('getAuthUser') ? getAuthUser() : $request->user();
            $key = $user ? 'user:' . $user->id : 'ip:' . $request->ip();

            return Limit::perMinute($perMinute)->by($key);
        });

        ResetPassword::toMailUsing(function ($notifiable, $token) {
            $url = url(route('password.reset', ['token' => $token, 'email' => $notifiable->email], false));

            return (new MailMessage)
                ->subject('Reset Password - WeCare')
                ->view('mail.reset-password', [
                    'url' => $url,
                    'name' => $notifiable->name,
                ]);
        });
    }
}
