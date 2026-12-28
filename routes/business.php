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

Route::get('/', [App\Http\Controllers\Business\Dashboard\DashboardController::class, 'index'])
    ->name('business.dashboard.index');

Route::get('/market', [App\Http\Controllers\Business\Market\MarketController::class, 'index'])
    ->name('business.market.index');

Route::middleware('sided.layout')->get('/market/create', [App\Http\Controllers\Business\Market\MarketController::class, 'create'])
    ->name('business.market.create');

Route::middleware('sided.layout')->get('/market/{productId}/show', [App\Http\Controllers\Business\Market\MarketController::class, 'show'])
    ->name('business.market.show');

Route::middleware('sided.layout')->get('/market/{productId}/edit', [App\Http\Controllers\Business\Market\MarketController::class, 'edit'])
    ->name('business.market.edit');

Route::prefix('/market/{productId}/images')->middleware('throttle:120,1,marketplace-images:')->group(function () {
    Route::post('/open', [App\Http\Controllers\Business\Market\MarketImageController::class, 'open'])->name('business.market.images.open');
    Route::get('/{token}', [App\Http\Controllers\Business\Market\MarketImageController::class, 'show']);
    Route::post('/{token}/{key}', [App\Http\Controllers\Business\Market\MarketImageController::class, 'upload']);
    Route::delete('/{token}/{key}', [App\Http\Controllers\Business\Market\MarketImageController::class, 'remove']);
});

Route::post('/market/{productId}/delete', [App\Http\Controllers\Business\Market\MarketController::class, 'destroy'])
    ->name('business.market.destroy');

Route::post('/market/{productId}/unpublish', [App\Http\Controllers\Business\Market\MarketController::class, 'unpublish'])
    ->name('business.market.unpublish');

Route::post('/market/{productId}/publish', [App\Http\Controllers\Business\Market\MarketController::class, 'publish'])
    ->name('business.market.publish');

Route::middleware('sided.layout')->group(function() {
    Route::get('/ads', [App\Http\Controllers\Business\Ads\AdsController::class, 'index'])
    ->name('business.ads.index');

    Route::get('/ads/create', [App\Http\Controllers\Business\Ads\AdsController::class, 'create'])
        ->name('business.ads.create');

    Route::get('/ads/{adId}/show', [App\Http\Controllers\Business\Ads\AdsController::class, 'show'])
        ->name('business.ads.show')->where('adId', '\d+');

    Route::get('/ads/{adId}/leads', [App\Http\Controllers\Business\Ads\AdsController::class, 'leads'])
        ->name('business.ads.leads')->where('adId', '\d+');

    Route::post('/ads/{adId}/leads/delete', [App\Http\Controllers\Business\Ads\AdsController::class, 'deleteLeads'])
        ->name('business.ads.leads.delete')->where('adId', '\d+');

    Route::get('/ads/{adId}/edit', [App\Http\Controllers\Business\Ads\AdsController::class, 'edit'])
        ->name('business.ads.edit')->where('adId', '\d+');
});

Route::middleware('sided.layout')->group(function() {
    Route::get('/jobs', [App\Http\Controllers\Business\Job\JobController::class, 'index'])
        ->name('business.jobs.index');

    Route::get('/jobs/create', [App\Http\Controllers\Business\Job\JobController::class, 'create'])
        ->name('business.jobs.create');

    Route::get('/jobs/{jobId}/show', [App\Http\Controllers\Business\Job\JobController::class, 'show'])
        ->name('business.jobs.show')->where('jobId', '\d+');

    Route::get('/jobs/{jobId}/edit', [App\Http\Controllers\Business\Job\JobController::class, 'edit'])
        ->name('business.jobs.edit')->where('jobId', '\d+');
});

Route::post('/jobs/{jobId}/delete', [App\Http\Controllers\Business\Job\JobController::class, 'destroy'])
    ->name('business.jobs.destroy')->where('jobId', '\d+');

Route::post('/ads/drafts', [App\Http\Controllers\Business\Ads\AdsController::class, 'storeDraft'])
    ->name('business.ads.drafts.store');

Route::patch('/ads/{adId}/draft', [App\Http\Controllers\Business\Ads\AdsController::class, 'updateDraft'])
    ->name('business.ads.drafts.update')->whereNumber('adId')->middleware('throttle:120,1');

Route::post('/ads/{adId}/revisions', [App\Http\Controllers\Business\Ads\AdsController::class, 'startRevision'])
    ->name('business.ads.revisions.start')->whereNumber('adId');

Route::post('/ads/{adId}/rename', [App\Http\Controllers\Business\Ads\AdsController::class, 'renameDraft'])
    ->name('business.ads.drafts.rename')->whereNumber('adId');

Route::post('/ads/{adId}/duplicate', [App\Http\Controllers\Business\Ads\AdsController::class, 'duplicate'])
    ->name('business.ads.duplicate')->whereNumber('adId');

Route::post('/ads/{adId}/delete', [App\Http\Controllers\Business\Ads\AdsController::class, 'destroy'])
    ->name('business.ads.destroy')->where('adId', '\d+');

Route::post('/ads/{adId}/restore-draft', [App\Http\Controllers\Business\Ads\AdsController::class, 'restoreDraft'])
    ->name('business.ads.drafts.restore')->whereNumber('adId');
Route::post('/ads/{adId}/archive', [App\Http\Controllers\Business\Ads\AdsController::class, 'archive'])
    ->name('business.ads.archive')->whereNumber('adId');
Route::post('/ads/{adId}/restore-archive', [App\Http\Controllers\Business\Ads\AdsController::class, 'restoreArchived'])
    ->name('business.ads.archive.restore')->whereNumber('adId');

Route::prefix('/ads/{adId}/advanced')->whereNumber('adId')->controller(App\Http\Controllers\Business\Ads\CampaignAdvancedController::class)->group(function () {
    Route::get('/', 'show')->name('business.ads.advanced');
    Route::post('/sets', 'createSet')->name('business.ads.advanced.set.store');
    Route::post('/sets/{setId}/duplicate', 'duplicateSet')->whereNumber('setId')->name('business.ads.advanced.set.duplicate');
    Route::post('/sets/{setId}/variants', 'createVariant')->whereNumber('setId')->name('business.ads.advanced.variant.store');
    Route::post('/variants/{variantId}/experiment', 'experiment')->whereNumber('variantId')->name('business.ads.advanced.experiment');
});

Route::prefix('/ads/media-library')->middleware('throttle:240,1')
    ->controller(\App\Http\Controllers\Business\Ads\CampaignMediaLibraryController::class)->group(function () {
        Route::get('/', 'index')->name('business.ads.media-library');
        Route::get('/batches', 'batches');
        Route::post('/batches', 'create');
        Route::get('/batches/{token}', 'show')->whereUuid('token');
        Route::patch('/batches/{token}', 'update')->whereUuid('token');
        Route::post('/batches/{token}/files', 'register')->whereUuid('token');
        Route::get('/batches/{token}/files/{id}/{action}', 'transfer')->whereUuid(['token', 'id'])->whereIn('action', ['status']);
        Route::post('/batches/{token}/files/{id}/{action}', 'transfer')->whereUuid(['token', 'id'])->whereIn('action', ['resume', 'complete', 'retry']);
    });

Route::prefix('/ads/{adId}/creative-upload')->whereNumber('adId')->middleware('throttle:120,1')->group(function () {
    Route::get('/', [\App\Http\Controllers\Business\Ads\AdCreativeUploadController::class, 'status'])->name('business.ads.creative.status');
    foreach (['start', 'resume', 'complete', 'retry', 'remove'] as $action) {
        Route::post('/'.$action, [\App\Http\Controllers\Business\Ads\AdCreativeUploadController::class, $action]);
    }
});

Route::prefix('/ads/creative-staging/{adId}')->whereUuid('adId')->middleware('throttle:120,1')->group(function () {
    Route::get('/', [\App\Http\Controllers\Business\Ads\AdCreativeUploadController::class, 'status'])->name('business.ads.creative.staging');
    foreach (['start', 'resume', 'complete', 'retry'] as $action) {
        Route::post('/'.$action, [\App\Http\Controllers\Business\Ads\AdCreativeUploadController::class, $action]);
    }
    Route::post('/remove', [\App\Http\Controllers\Business\Ads\AdCreativeUploadController::class, 'removeStaged']);
});

Route::post('/ads/{adId}/pause', [App\Http\Controllers\Business\Ads\AdsController::class, 'pause'])->name('business.ads.pause')
    ->where('adId', '\d+');

Route::post('/ads/{adId}/disable-renewal', [App\Http\Controllers\Business\Ads\AdsController::class, 'disableRenewal'])
    ->name('business.ads.disable-renewal')->whereNumber('adId');

Route::post('/ads/{adId}/publish', [App\Http\Controllers\Business\Ads\AdsController::class, 'publish'])->name('business.ads.publish')
    ->where('adId', '\d+');

Route::post('/jobs/{jobId}/unpublish', [App\Http\Controllers\Business\Job\JobController::class, 'unpublish'])
    ->name('business.jobs.unpublish')->where('jobId', '\d+');

Route::post('/jobs/{jobId}/publish', [App\Http\Controllers\Business\Job\JobController::class, 'publish'])
    ->name('business.jobs.publish')->where('jobId', '\d+');

Route::middleware('features.status:wallet')->get('/wallet', [App\Http\Controllers\Business\Wallet\WalletController::class, 'index'])
    ->name('business.wallet.index');
Route::middleware('features.status:wallet')->post('/wallet/reward/claim', [App\Http\Controllers\Business\Wallet\WalletController::class, 'claimReward'])
    ->name('business.wallet.reward.claim');

Route::middleware('features.status:wallet')->get('/wallet/cashouts', [App\Http\Controllers\Business\Wallet\WalletController::class, 'index'])
    ->name('business.wallet.cashouts');

Route::middleware('features.status:wallet')->get('/wallet/cashouts/new', [App\Http\Controllers\Business\Wallet\WalletController::class, 'createCashout'])
    ->name('business.wallet.create-cashout');

Route::get('/notifications', [App\Http\Controllers\Business\Notifications\NotificationController::class, 'index'])
    ->name('business.notifications.index');

Route::get('/settings', [App\Http\Controllers\Business\Settings\SettingsController::class, 'index'])
    ->name('business.settings.index');

Route::get('/settings/edit', [App\Http\Controllers\Business\Settings\SettingsController::class, 'edit'])
    ->name('business.settings.edit');

Route::post('/ads/{adId}/restore-post', [App\Http\Controllers\Business\Ads\AdsController::class, 'restorePost'])->name('business.ads.post.restore')->whereNumber('adId');
