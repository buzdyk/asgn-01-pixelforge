<?php

use App\Http\Controllers\GenerationController;
use App\Http\Controllers\HistoryController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::middleware(['auth'])->group(function () {
    Route::inertia('generate', 'Generate')->name('generate');
    Route::get('history', [HistoryController::class, 'index'])->name('history');
    Route::post('generations', [GenerationController::class, 'store'])->name('generations.store');
    Route::get('generations/{generation}', [GenerationController::class, 'show'])->name('generations.show');
});

require __DIR__.'/settings.php';
