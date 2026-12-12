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

Route::post('/people', [App\Http\Controllers\Api\User\Explore\ExploreController::class, 'getPeople']);
Route::post('/posts', [App\Http\Controllers\Api\User\Explore\ExploreController::class, 'getPosts']);
Route::post('/search-intent', [App\Http\Controllers\Api\User\Explore\ExploreController::class, 'recordSearchIntent']);
