<?php

use App\Http\Controllers\HistoryController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function (Request $request) {
    if ($request->user() !== null) {
        return redirect()->route('generate');
    }

    return Inertia::render('Welcome');
})->name('home');

Route::middleware(['auth'])->group(function () {
    Route::inertia('generate', 'Generate')->name('generate');
    Route::get('history', [HistoryController::class, 'index'])->name('history');
});

require __DIR__.'/settings.php';
