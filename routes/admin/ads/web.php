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

Route::get('/', [App\Http\Controllers\Admin\Ad\AdController::class, 'index'])->name('admin.ads.index');
Route::get('/pending-count', [App\Http\Controllers\Admin\Ad\AdController::class, 'pending'])->name('admin.ads.pending');

Route::middleware('sided.layout')->get('/show/{adId}', [App\Http\Controllers\Admin\Ad\AdController::class, 'show'])->name('admin.ads.show');
Route::post('/destroy/{adId}', [App\Http\Controllers\Admin\Ad\AdController::class, 'destroy'])->name('admin.ads.destroy');
Route::post('/bulk-approve', [App\Http\Controllers\Admin\Ad\AdController::class, 'bulkApprove'])->name('admin.ads.bulk-approve');
Route::post('/approve/{adId}', [App\Http\Controllers\Admin\Ad\AdController::class, 'approve'])->name('admin.ads.approve');
Route::post('/reject/{adId}', [App\Http\Controllers\Admin\Ad\AdController::class, 'reject'])->name('admin.ads.reject');
Route::post('/{adId}/control', [App\Http\Controllers\Admin\Ad\AdController::class, 'control'])->whereNumber('adId')->name('admin.ads.control');

Route::post('/show/{adId}/revisions/{revisionId}', [App\Http\Controllers\Admin\Ad\AdController::class, 'decideRevision'])
    ->name('admin.ads.revisions.decide')->whereNumber(['adId', 'revisionId']);
Route::post('/{adId}/creative-variants/{variantId}/decide', [App\Http\Controllers\Admin\Ad\AdController::class, 'decideVariant'])
    ->name('admin.ads.variants.decide')->whereNumber(['adId', 'variantId']);
