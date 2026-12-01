<?php

use App\Http\Controllers\CreditPurchaseController;
use App\Http\Controllers\EstimateController;
use App\Http\Controllers\FakePixelforgeImageController;
use App\Http\Controllers\GenerationController;
use App\Http\Controllers\HistoryController;
use App\Http\Controllers\RetryGenerationController;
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
    Route::post('generations', [GenerationController::class, 'store'])->name('generations.store');
    Route::post('generations/estimate', EstimateController::class)->middleware('throttle:estimates')->name('generations.estimate');
    Route::get('generations/{generation}', [GenerationController::class, 'show'])->name('generations.show');
    Route::post('generations/{generation}/retry', RetryGenerationController::class)->name('generations.retry');
    Route::post('credits/purchases', CreditPurchaseController::class)->name('credits.purchase');
});

// The image URL of the fake driver, outside the auth group: the signature is the access.
Route::get('fake-pixelforge/images/{id}', FakePixelforgeImageController::class)->name('fake-pixelforge.image');

require __DIR__.'/settings.php';
require __DIR__.'/admin.php';
