<?php

use Illuminate\Support\Facades\Route;

// Each admin route goes in this group: tests/Feature/Admin/AdminRoutesTest.php fails on a route
// under admin/ without can:admin.
Route::prefix('admin')->name('admin.')->middleware(['auth', 'can:admin'])->group(function () {
    Route::inertia('/', 'admin/Index')->name('index');
});
