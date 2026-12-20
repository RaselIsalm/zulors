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

Route::get('/feed', [App\Http\Controllers\Api\User\Story\StoryController::class, 'getFeed']);
Route::get('/rail', [App\Http\Controllers\Api\User\Story\StoryController::class, 'getRail']);
Route::get('/stories/{storyId}', [App\Http\Controllers\Api\User\Story\StoryController::class, 'getStories']);
Route::get('/views/{frameId}', [App\Http\Controllers\Api\User\Story\StoryController::class, 'getStoryViews']);
Route::post('/views/record', [App\Http\Controllers\Api\User\Story\StoryController::class, 'recordView']);
Route::post('/views/creator-start', [App\Http\Controllers\Api\User\Story\StoryController::class, 'startCreatorViewSession']);
Route::post('/views/creator-complete', [App\Http\Controllers\Api\User\Story\StoryController::class, 'completeCreatorViewSession']);
Route::post('/reactions/toggle', [App\Http\Controllers\Api\User\Story\StoryController::class, 'toggleReaction']);
Route::post('/likes/toggle', [App\Http\Controllers\Api\User\Story\StoryController::class, 'toggleLike']);
Route::delete('/delete', [App\Http\Controllers\Api\User\Story\StoryController::class, 'deleteStory']);
