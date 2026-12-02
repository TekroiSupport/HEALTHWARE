<?php

use App\Domain\Identity\Navigation;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', fn () => Inertia::render('Home'))->name('home.index');

// A menu entry whose module is not built yet. Unknown keys are 404.
Route::get('/coming-soon/{key}', function (string $key) {
    $label = Navigation::label($key) ?? abort(404);

    return Inertia::render('ComingSoon', ['label' => $label]);
})->where('key', '[a-z-]+')->name('coming-soon');
