<?php
/*
|--------------------------------------------------------------------------
| Zulors - The Ultimate Zulors Web Application.
|--------------------------------------------------------------------------
| Author: Mansur Terla. Full-Stack Web Developer, UI/UX Designer.
| Website: www.terla.me
| E-mail: mansurtl.contact@gmail.com
| Instagram: @mansur_terla
| Telegram: @mansurtl_contact
|--------------------------------------------------------------------------
| Copyright (c)  Zulors. All rights reserved.
|--------------------------------------------------------------------------
*/

use Illuminate\Support\Facades\Route;

Route::get('/data', [App\Http\Controllers\Api\User\Wallet\WalletController::class, 'getData']);
Route::post('/reward/claim', [App\Http\Controllers\Api\User\Wallet\WalletController::class, 'claimReward']);
Route::get('/payment/providers', [App\Http\Controllers\Api\User\Wallet\WalletController::class, 'getPaymentProviders']);
Route::get('/nowpayments/currencies', [App\Http\Controllers\Api\User\Wallet\WalletController::class, 'nowPaymentsCurrencies']);
Route::post('/deposit', [App\Http\Controllers\Api\User\Wallet\WalletController::class, 'createDepositPayment']);
Route::post('/transfer', [App\Http\Controllers\Api\User\Wallet\WalletController::class, 'makeTransfer']);
Route::get('/transactions', [App\Http\Controllers\Api\User\Wallet\WalletController::class, 'getTransactions']);
Route::get('/receiver/find', [App\Http\Controllers\Api\User\Wallet\WalletController::class, 'getReceivers']);
Route::get('/receiver/history', [App\Http\Controllers\Api\User\Wallet\WalletController::class, 'getReceiverHistory']);

Route::prefix('virtual-cards')
    ->middleware(['user.status', 'features.status:wallet'])
    ->controller(App\Http\Controllers\Api\User\Wallet\VirtualCardController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::post('/draft', 'draft')->middleware('throttle:12,1,virtual-card-draft:');
        Route::post('/', 'store')->middleware('throttle:12,1,virtual-card-create:');
        Route::get('/{id}', 'show')->whereUuid('id');
        Route::get('/{id}/activity', 'activity')->whereUuid('id');
        Route::post('/{id}/reveal', 'reveal')->whereUuid('id')->middleware('throttle:5,1,virtual-card-reveal:');
        Route::post('/{id}/status', 'status')->whereUuid('id')->middleware('throttle:12,1,virtual-card-status:');
        Route::post('/{id}/move', 'move')->whereUuid('id')->middleware('throttle:6,1,virtual-card-move:');
        Route::post('/{id}/limits', 'limits')->whereUuid('id')->middleware('throttle:12,1,virtual-card-limits:');
    });
