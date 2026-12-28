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

Route::get('/feed', [App\Http\Controllers\Api\User\Timeline\FeedController::class, 'getFeed']);
Route::post('/feed/resume', [App\Http\Controllers\Api\User\Timeline\FeedController::class, 'resumeHome']);
Route::post('/feed/reels/resume', [App\Http\Controllers\Api\User\Timeline\FeedController::class, 'resumeReels']);
Route::get('/update', [App\Http\Controllers\Api\User\Timeline\FeedController::class, 'getFeedUpdate']);

Route::get('/posts/engagements', [App\Http\Controllers\Api\User\Timeline\PostEngagementController::class, 'snapshots']);
Route::get('/post/{hashId}/insights', [App\Http\Controllers\Api\User\Timeline\PostEngagementController::class, 'insights']);
Route::post('/post/{postId}/restore', [App\Http\Controllers\Api\User\Timeline\PostEngagementController::class, 'restore'])->whereNumber('postId');

Route::get('/post/{hashId}', [App\Http\Controllers\Api\User\Timeline\FeedController::class, 'getPostData']);
Route::get('/post/{hashId}/reactions', App\Http\Controllers\Api\User\Timeline\PostReactionPeopleController::class);

Route::get('/post/{hashId}/comments', [App\Http\Controllers\Api\User\Timeline\FeedController::class, 'getPostComments']);
Route::get('/post/{hashId}/comment-threads', [App\Http\Controllers\Api\User\Timeline\CommentThreadController::class, 'roots']);
Route::get('/post/{hashId}/comment-threads/{rootId}/replies', [App\Http\Controllers\Api\User\Timeline\CommentThreadController::class, 'replies']);

Route::post('/post/poll/vote', [App\Http\Controllers\Api\User\Timeline\PostPollController::class, 'votePoll']);

Route::post('/post/bookmarks/add', [App\Http\Controllers\Api\User\Timeline\PostController::class, 'bookmarkPost'])->middleware(App\Http\Middleware\PostMutation::class);

Route::post('/post/share/add', [App\Http\Controllers\Api\User\Timeline\PostController::class, 'sharePost'])->middleware(App\Http\Middleware\PostMutation::class);

Route::post('/telemetry/events', [App\Http\Controllers\Api\User\Timeline\Telemetry\TelemetryController::class, 'store']);

Route::post('/post/reaction/add', [App\Http\Controllers\Api\User\Timeline\PostController::class, 'addReaction'])->middleware(App\Http\Middleware\PostMutation::class);

Route::post('/post/comment/create', [App\Http\Controllers\Api\User\Timeline\CommentController::class, 'createComment'])->middleware(App\Http\Middleware\PostMutation::class);
Route::put('/post/comment/update', [App\Http\Controllers\Api\User\Timeline\CommentController::class, 'updateComment'])->middleware(App\Http\Middleware\PostMutation::class);

Route::put('/post/update', [App\Http\Controllers\Api\User\Timeline\PostController::class, 'updatePost']);

Route::delete('/post/delete', [App\Http\Controllers\Api\User\Timeline\PostController::class, 'deletePost']);

Route::delete('/post/comment/delete', [App\Http\Controllers\Api\User\Timeline\CommentController::class, 'deleteComment'])->middleware(App\Http\Middleware\PostMutation::class);

Route::post('/comment/reaction/add', [App\Http\Controllers\Api\User\Timeline\CommentController::class, 'addReaction']);
