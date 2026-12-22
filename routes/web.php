<?php

use App\Http\Controllers\DataVersionController;
use App\Http\Controllers\PrintLeaveApplicationController;
use App\Http\Controllers\PrintLeaveCardController;
use Illuminate\Support\Facades\Route;

// Every screen is the Filament panel, starting at `/`. These are the plain
// pages beside it, made to be printed, and what an open page asks to know
// when to refresh. auth.session ends a session here too once its password
// changes, as the panel's own middleware does.
Route::middleware(['auth', 'auth.session'])->group(function (): void {
    Route::get('/leave-applications/{leaveApplication}/print', PrintLeaveApplicationController::class)->name('leave-applications.print');
    Route::get('/leave-cards/{employee}/{year}/print', PrintLeaveCardController::class)->whereNumber('year')->name('leave-cards.print');
    Route::get('/data-version', DataVersionController::class)->name('data-version');
});
