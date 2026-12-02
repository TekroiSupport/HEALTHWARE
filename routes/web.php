<?php

use App\Domain\Identity\Navigation;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\TwoFactorController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Sign-in (docs/SPEC.md section 3.4)
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
});

Route::middleware('auth')->group(function () {
    Route::get('/two-factor/setup', [TwoFactorController::class, 'setup'])->name('two-factor.setup');
    Route::post('/two-factor/setup', [TwoFactorController::class, 'confirm'])->name('two-factor.confirm');
    Route::get('/two-factor', [TwoFactorController::class, 'challenge'])->name('two-factor.challenge');
    Route::post('/two-factor', [TwoFactorController::class, 'verify'])->name('two-factor.verify');
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
});

// The app: both sign-in factors passed
Route::middleware(['auth', 'two-factor'])->group(function () {
    Route::get('/', fn () => Inertia::render('Home'))->name('home.index');

    // A menu entry whose module is not built yet. Unknown keys are 404.
    Route::get('/coming-soon/{key}', function (string $key) {
        $label = Navigation::label($key) ?? abort(404);

        return Inertia::render('ComingSoon', ['label' => $label]);
    })->where('key', '[a-z-]+')->name('coming-soon');
});
