<?php

use Illuminate\Support\Facades\Route;

Route::get('/', [App\Http\Controllers\Admin\Acquiring\AcquiringController::class, 'index'])
    ->name('admin.acquiring.index');

Route::get('/edit/{provider}', [App\Http\Controllers\Admin\Acquiring\AcquiringController::class, 'edit'])
    ->name('admin.acquiring.edit');

Route::post('/edit/nowpayments', [App\Http\Controllers\Admin\Acquiring\AcquiringController::class, 'updateNowPayments'])
    ->name('admin.acquiring.nowpayments.update');

Route::post('/edit/nowpayments/reveal', [App\Http\Controllers\Admin\Acquiring\AcquiringController::class, 'revealNowPayments'])
    ->middleware('throttle:5,1,nowpayments-reveal:')->name('admin.acquiring.nowpayments.reveal');

Route::get('/virtual-cards', [App\Http\Controllers\Admin\Acquiring\VirtualCardsController::class, 'show'])
    ->name('admin.acquiring.virtual-cards.show');
Route::post('/virtual-cards', [App\Http\Controllers\Admin\Acquiring\VirtualCardsController::class, 'update'])
    ->middleware('throttle:8,1,airwallex-config:')->name('admin.acquiring.virtual-cards.update');
