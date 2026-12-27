<?php

use App\Http\Controllers\Admin\Creator\CreatorMonetizationController;
use Illuminate\Support\Facades\Route;

Route::get('/', [CreatorMonetizationController::class, 'index'])->name('admin.creator-monetization.index');
Route::get('/history', [CreatorMonetizationController::class, 'history'])->name('admin.creator-monetization.history');
Route::post('/settings', [CreatorMonetizationController::class, 'updateSettings'])->name('admin.creator-monetization.settings');
Route::post('/applications/{application}/review', [CreatorMonetizationController::class, 'review'])->name('admin.creator-monetization.review');
Route::post('/payout-accounts/{payoutAccount}/review', [CreatorMonetizationController::class, 'reviewPayoutAccount'])->name('admin.creator-monetization.payout-accounts.review');
Route::post('/appeals/{appealId}/review', [CreatorMonetizationController::class, 'reviewAppeal'])->name('admin.creator-monetization.appeals.review');
Route::post('/traffic/{flagId}/review', [CreatorMonetizationController::class, 'reviewTraffic'])->name('admin.creator-monetization.traffic.review');
Route::post('/adjustments', [CreatorMonetizationController::class, 'adjustEarnings'])->name('admin.creator-monetization.adjustments');
