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
Route::get('/virtual-cards/ordering', [App\Http\Controllers\Admin\Acquiring\VirtualCardsController::class, 'ordering'])
    ->name('admin.acquiring.virtual-cards.ordering');
Route::post('/virtual-cards/members', [App\Http\Controllers\Admin\Acquiring\VirtualCardsController::class, 'membership'])
    ->middleware('throttle:10,1,card-members:')->name('admin.acquiring.virtual-cards.membership');
Route::get('/virtual-cards/cards', [App\Http\Controllers\Admin\Acquiring\VirtualCardsController::class, 'cards'])
    ->name('admin.acquiring.virtual-cards.cards');
Route::get('/virtual-cards/cards/{card}', [App\Http\Controllers\Admin\Acquiring\VirtualCardsController::class, 'card'])
    ->name('admin.acquiring.virtual-cards.card');
Route::get('/virtual-cards/exceptions', [App\Http\Controllers\Admin\Acquiring\VirtualCardsController::class, 'exceptions'])
    ->name('admin.acquiring.virtual-cards.exceptions');
Route::get('/virtual-cards/webhooks', [App\Http\Controllers\Admin\Acquiring\VirtualCardsController::class, 'webhooks'])
    ->name('admin.acquiring.virtual-cards.webhooks');
