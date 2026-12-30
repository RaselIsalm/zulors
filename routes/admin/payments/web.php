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

Route::get('/', [App\Http\Controllers\Admin\Payment\PaymentController::class, 'index'])->name('admin.payments.index');

Route::get('/show/{paymentId}', [App\Http\Controllers\Admin\Payment\PaymentController::class, 'show'])->name('admin.payments.show');

Route::post('/nowpayments/{paymentId}/review', [App\Http\Controllers\Admin\Payment\PaymentController::class, 'review'])
    ->whereNumber('paymentId')->middleware('throttle:8,1,nowpayments-review:')->name('admin.nowpayments.review');

Route::post('/binance/{depositId}/review', [App\Http\Controllers\Payment\Binance\BinanceDepositController::class, 'review'])->middleware('throttle:binance-reviews')->name('admin.binance.review');

Route::get('/binance/notices', [App\Http\Controllers\Payment\Binance\BinanceDepositController::class, 'notices'])->name('admin.binance.notices');
Route::get('/binance/notices/{noticeId}', [App\Http\Controllers\Payment\Binance\BinanceDepositController::class, 'candidates'])->whereNumber('noticeId')->name('admin.binance.candidates');
Route::post('/binance/{depositId}/verify-internal', [App\Http\Controllers\Payment\Binance\BinanceDepositController::class, 'verifyInternal'])->whereNumber('depositId')->middleware('throttle:binance-reviews')->name('admin.binance.verify-internal');
