<?php

use App\Http\Controllers\ProfileQueueController;
use Illuminate\Support\Facades\Route;

if (app()->environment('local', 'testing')) {
    Route::view('/', 'queue')->name('queue.index');
    Route::get('/refreshes', [ProfileQueueController::class, 'index'])->name('refreshes.index');
    Route::post('/refreshes', [ProfileQueueController::class, 'store'])->middleware('throttle:10,1');
} else {
    Route::view('/', 'welcome');
}
