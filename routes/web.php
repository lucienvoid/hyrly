<?php

use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\Platform\PlatformOverviewController;
use App\Http\Controllers\Platform\SupportAccessController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified', 'two-factor.enforced'])->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');

    Route::middleware(['org.access'])
        ->prefix('organizations/{organization}')
        ->name('organizations.')
        ->scopeBindings()
        ->group(function () {
            Route::get('/', [OrganizationController::class, 'show'])->name('show');
        });
});

Route::middleware(['auth', 'verified', 'platform.access', 'two-factor.enforced'])
    ->prefix('platform')
    ->name('platform.')
    ->group(function () {
        Route::get('/', PlatformOverviewController::class)->name('overview');
        Route::post('support-access', [SupportAccessController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('support-access.store');
        Route::delete('support-access/{supportAccessSession}', [SupportAccessController::class, 'destroy'])->name('support-access.destroy');
    });

require __DIR__.'/settings.php';
