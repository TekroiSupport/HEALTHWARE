<?php

use App\Domain\Identity\Navigation;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\OtpController;
use App\Http\Controllers\DoctorController;
use App\Http\Controllers\NotYetPostedController;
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

    // Accounts (docs/SPEC.md section 8.1)
    Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index');
    Route::get('/accounts/{account}', [AccountController::class, 'show'])->whereNumber('account')->name('accounts.show');
    Route::middleware('sales.write')->group(function () {
        Route::get('/accounts/new', [AccountController::class, 'create'])->name('accounts.create');
        Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
        Route::get('/accounts/{account}/edit', [AccountController::class, 'edit'])->whereNumber('account')->name('accounts.edit');
        Route::put('/accounts/{account}', [AccountController::class, 'update'])->whereNumber('account')->name('accounts.update');
        Route::post('/accounts/{account}/departments', [AccountController::class, 'storeDepartment'])->whereNumber('account')->name('accounts.departments.store');
        Route::put('/accounts/{account}/departments/{department}', [AccountController::class, 'updateDepartment'])->whereNumber(['account', 'department'])->name('accounts.departments.update');
        Route::delete('/accounts/{account}/departments/{department}', [AccountController::class, 'destroyDepartment'])->whereNumber(['account', 'department'])->name('accounts.departments.destroy');
    });

    // Doctors (docs/SPEC.md sections 8.1 and 23.3)
    Route::get('/doctors', [DoctorController::class, 'index'])->name('doctors.index');
    Route::get('/doctors/{doctor}', [DoctorController::class, 'show'])->whereNumber('doctor')->name('doctors.show');
    Route::middleware('sales.write')->group(function () {
        Route::post('/accounts/{account}/doctors', [DoctorController::class, 'store'])->whereNumber('account')->name('accounts.doctors.store');
        Route::post('/accounts/{account}/doctors/link', [DoctorController::class, 'link'])->whereNumber('account')->name('accounts.doctors.link');
        Route::delete('/accounts/{account}/doctors/{doctor}', [DoctorController::class, 'unlink'])->whereNumber(['account', 'doctor'])->name('accounts.doctors.unlink');
        Route::put('/doctors/{doctor}', [DoctorController::class, 'update'])->whereNumber('doctor')->name('doctors.update');
        Route::post('/doctors/{doctor}/primary/{account}', [DoctorController::class, 'makePrimary'])->whereNumber(['doctor', 'account'])->name('doctors.primary');
        Route::post('/doctors/{doctor}/consents', [DoctorController::class, 'recordConsent'])->whereNumber('doctor')->name('doctors.consents.store');
    });

    // Changes on their way to SAP (docs/SPEC.md section 6)
    Route::get('/not-yet-posted', [NotYetPostedController::class, 'index'])->name('not-yet-posted.index');
    Route::post('/not-yet-posted/{item}/repost', [NotYetPostedController::class, 'repost'])->name('not-yet-posted.repost');

    // A menu entry whose module is not built yet. Unknown keys are 404.
    Route::get('/coming-soon/{key}', function (string $key) {
        $label = Navigation::label($key) ?? abort(404);

        return Inertia::render('ComingSoon', ['label' => $label]);
    })->where('key', '[a-z-]+')->name('coming-soon');
});
