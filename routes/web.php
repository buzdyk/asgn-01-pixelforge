<?php

use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('generate', 'Generate')->name('generate');
    Route::inertia('history', 'History')->name('history');
});

require __DIR__.'/settings.php';
