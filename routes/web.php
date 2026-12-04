<?php

use Illuminate\Routing\RedirectController;
use Illuminate\Support\Facades\Route;
use StefanStifter\SiteAnalytics\Http\Controllers\AgentsController;
use StefanStifter\SiteAnalytics\Http\Controllers\ClicksController;
use StefanStifter\SiteAnalytics\Http\Controllers\OverviewController;
use StefanStifter\SiteAnalytics\Http\Controllers\SearchesController;
use StefanStifter\SiteAnalytics\Http\Controllers\SystemController;
use StefanStifter\SiteAnalytics\SiteAnalyticsServiceProvider;

Route::get('/', OverviewController::class)->name('overview');
Route::get('searches', SearchesController::class)->name('searches');

if (config('site-analytics.clicks.enabled', true)) {
    Route::get('clicks', ClicksController::class)->name('clicks');
}

if (config('site-analytics.agents.enabled', true)) {
    Route::get('agents', AgentsController::class)->name('agents');
}

// The Users tab of 0.2 is gone; links to it still land on the Overview.
Route::get('users', RedirectController::class)
    ->defaults('destination', '/'.trim(config('site-analytics.routes.prefix'), '/'))
    ->defaults('status', 302)
    ->name('users');

Route::get('system', [SystemController::class, 'show'])->name('system');
Route::middleware('can:'.SiteAnalyticsServiceProvider::MANAGE_GATE)->group(function (): void {
    Route::post('system/geoip', [SystemController::class, 'updateCountryDatabase'])->name('system.geoip');
    Route::post('system/prune', [SystemController::class, 'prune'])->name('system.prune');
});
