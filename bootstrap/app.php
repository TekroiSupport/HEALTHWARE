<?php

use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureDealer;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepDealersInPortal;
use App\Http\Middleware\RejectAdminOnSalesWrite;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // behind the tunnel on the same server (docs/SPEC.md section 20): trust it for https and the visitor's address
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);
        // signed by the WhatsApp provider instead (docs/SPEC.md section 17)
        $middleware->validateCsrfTokens(except: ['webhooks/*']);
        $middleware->web(append: [
            HandleInertiaRequests::class,
        ]);
        $middleware->alias([
            'two-factor' => EnsureTwoFactorPassed::class,
            'sales.write' => RejectAdminOnSalesWrite::class,
            'portal' => KeepDealersInPortal::class,
            'dealer' => EnsureDealer::class,
            'admin' => EnsureAdmin::class,
        ]);
        $middleware->redirectUsersTo(fn () => route('home.index'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
