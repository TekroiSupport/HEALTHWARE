<?php

namespace App\Providers;

use Anthropic\Client as AnthropicClient;
use App\Ai\AccountSummarizer;
use App\Ai\AskRouter;
use App\Ai\ClaudeJson;
use App\Ai\ClaudeRouter;
use App\Ai\ClaudeSummarizer;
use App\Ai\ClaudeWriter;
use App\Ai\FollowUpWriter;
use App\Ai\NoAiRouter;
use App\Ai\NoAiSummarizer;
use App\Ai\NoAiWriter;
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

        $this->app->bind(ClaudeJson::class, fn () => new ClaudeJson(
            new AnthropicClient(apiKey: (string) config('services.ai.api_key'), requestOptions: ['timeout' => (float) config('services.ai.timeout'), 'maxRetries' => 2]),
            (string) config('services.ai.model'),
        ));
        $ai = fn () => match (config('services.ai.driver')) {
            'none' => false,
            'anthropic' => true,
            default => throw new InvalidArgumentException('Unknown AI_DRIVER: '.config('services.ai.driver')),
        };
        $this->app->bind(FollowUpWriter::class, fn ($app) => $ai() ? new ClaudeWriter($app->make(ClaudeJson::class)) : new NoAiWriter);
        $this->app->bind(AccountSummarizer::class, fn ($app) => $ai() ? new ClaudeSummarizer($app->make(ClaudeJson::class)) : new NoAiSummarizer);
        $this->app->bind(AskRouter::class, fn ($app) => $ai() ? new ClaudeRouter($app->make(ClaudeJson::class)) : new NoAiRouter);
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
