<?php

use App\Domain\Identity\Navigation;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\OtpController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Sign-in (docs/SPEC.md section 3.4)
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
});

Route::middleware('auth')->group(function () {
    Route::get('/verify', [OtpController::class, 'show'])->name('otp.show');
    Route::post('/verify', [OtpController::class, 'verify'])->middleware('throttle:10,1')->name('otp.verify');
    Route::post('/verify/resend', [OtpController::class, 'resend'])->middleware('throttle:6,1')->name('otp.resend');
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
});

// The app: password and SMS code both passed
Route::middleware(['auth', 'two-factor'])->group(function () {
    Route::get('/', fn () => Inertia::render('Home'))->name('home.index');

    // A menu entry whose module is not built yet. Unknown keys are 404.
    Route::get('/coming-soon/{key}', function (string $key) {
        $label = Navigation::label($key) ?? abort(404);

        return Inertia::render('ComingSoon', ['label' => $label]);
    })->where('key', '[a-z-]+')->name('coming-soon');
});
