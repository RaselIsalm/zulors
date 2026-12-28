<?php

use App\Http\Controllers\Api\User\Creator\CreatorDashboardController;
use Illuminate\Support\Facades\Route;

Route::get('/status', [CreatorDashboardController::class, 'status']);
Route::post('/apply', [CreatorDashboardController::class, 'apply']);
Route::post('/payout-account', [CreatorDashboardController::class, 'savePayoutAccount']);
Route::post('/appeals', [CreatorDashboardController::class, 'submitAppeal']);
Route::get('/appeals', [CreatorDashboardController::class, 'appeals']);
Route::get('/adjustments', [CreatorDashboardController::class, 'adjustments']);
Route::get('/dashboard', [CreatorDashboardController::class, 'dashboard']);
Route::get('/content', [CreatorDashboardController::class, 'contentLibrary']);
Route::get('/posts/{postId}/insights', [CreatorDashboardController::class, 'postInsights'])->whereNumber('postId');
Route::get('/stories/{frameId}/insights', [CreatorDashboardController::class, 'storyInsights'])->whereNumber('frameId');
