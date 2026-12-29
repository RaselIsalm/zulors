<?php

use App\Http\Controllers\Payment\Binance\BinanceDepositController;
use Illuminate\Support\Facades\Route;

Route::get('/payment/binance', [BinanceDepositController::class, 'index'])->name('binance.deposits.index');
Route::get('/payment/binance/{uuid}', [BinanceDepositController::class, 'show'])->whereUuid('uuid')->name('binance.deposits.show');
Route::post('/payment/binance/{uuid}', [BinanceDepositController::class, 'submit'])->whereUuid('uuid')
    ->middleware('throttle:binance-claims')->name('binance.deposits.submit');
Route::get('/payment/binance/{uuid}/status', [BinanceDepositController::class, 'status'])->whereUuid('uuid')
    ->middleware('throttle:binance-status')->name('binance.deposits.status');
