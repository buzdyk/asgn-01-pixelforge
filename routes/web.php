<?php

use App\Http\Controllers\HistoryController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::middleware(['auth'])->group(function () {
    Route::inertia('generate', 'Generate')->name('generate');
    Route::get('history', [HistoryController::class, 'index'])->name('history');
});

require __DIR__.'/settings.php';
