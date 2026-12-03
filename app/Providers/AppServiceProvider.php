<?php

namespace App\Providers;

use App\Messaging\CloudWhatsAppSender;
use App\Messaging\LogWhatsAppSender;
use App\Messaging\WhatsAppSender;
use App\Sap\SapDocumentLookup;
use App\Sap\SqlDocumentLookup;
use App\Services\Settings;
use App\Sms\LogSmsSender;
use App\Sms\SmsSender;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(SapDocumentLookup::class, SqlDocumentLookup::class);

        $this->app->singleton(SmsSender::class, fn () => match (config('services.sms.driver')) {
            'log' => new LogSmsSender,
            default => throw new InvalidArgumentException('Unknown SMS_DRIVER: '.config('services.sms.driver')),
        });

        $this->app->singleton(WhatsAppSender::class, fn () => match (config('services.whatsapp.driver')) {
            'log' => new LogWhatsAppSender,
            'cloud' => new CloudWhatsAppSender(
                (string) config('services.whatsapp.url'), (string) config('services.whatsapp.version'),
                (string) config('services.whatsapp.phone_number_id'), (string) config('services.whatsapp.token'),
            ),
            default => throw new InvalidArgumentException('Unknown WHATSAPP_DRIVER: '.config('services.whatsapp.driver')),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // business settings Admin changed override config/crm.php (docs/SPEC.md section 23.8)
        Settings::apply();
    }
}
