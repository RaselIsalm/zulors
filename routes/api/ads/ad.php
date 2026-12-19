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

Route::get('/ad', [App\Http\Controllers\Api\Ad\AdController::class, 'getAd']);
Route::get('/marketplace-detail/{productId}', [App\Http\Controllers\Api\Ad\AdController::class, 'marketplaceDetail']);
Route::get('/click/{adId}', [App\Http\Controllers\Api\Ad\AdController::class, 'click'])->where('adId', '\d+');
Route::post('/event/{adId}', [App\Http\Controllers\Api\Ad\AdController::class, 'event'])->where('adId', '\d+');
Route::post('/deliveries/{deliveryId}/viewable', [App\Http\Controllers\Api\Ad\AdController::class, 'viewable'])->whereUuid('deliveryId');
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/{adId}/message-entry', [App\Http\Controllers\Api\User\Chat\ChatController::class, 'launchAdChat'])->whereNumber('adId');
    Route::get('/{adId}/details', [App\Http\Controllers\Api\Ad\AdController::class, 'details'])->whereNumber('adId');
    Route::get('/engagements/{adId}', [App\Http\Controllers\Api\Ad\AdController::class, 'engagements'])->where('adId', '\d+');
    Route::post('/engage/{adId}', [App\Http\Controllers\Api\Ad\AdController::class, 'engage'])->where('adId', '\d+');
});
