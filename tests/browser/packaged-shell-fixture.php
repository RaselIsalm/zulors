<?php
$app = require __DIR__.'/ad-builder-bootstrap.php';
Illuminate\Support\Facades\Artisan::call('migrate', ['--force'=>true]);
Illuminate\Support\Facades\URL::forceRootUrl('https://zulors.com');
Illuminate\Support\Facades\URL::forceScheme('https');
$user = Tests\Support\AdBuilderFixtures::createUser('packaged-home');
Illuminate\Support\Facades\Auth::guard('web')->setUser($user);
$post = $user->posts()->create(['type'=>'text','status'=>'active','content'=>'Packaged cached Home fixture','title'=>'Packaged cached Home fixture']);
$post = App\Models\Post::query()->timelineFormatPosts()->findOrFail($post->id);
$data = [
    'schema'=>1,'enabled'=>true,'embeds'=>app(App\Support\Bootstrap\RuntimeEmbeds::class)->toArray(),
    'auth'=>['status'=>true, 'user'=>app(App\Support\Bootstrap\AuthenticatedUserData::class)->from($user)],
    'feed_policy_version'=>app(App\Services\Timeline\FeedPolicy::class)->cacheVersion($user),
    'realtime'=>['reverb'=>['enabled'=>false]],
];
file_put_contents(getenv('AD_BUILDER_TEST_DIR').'/shell-fixture.json', json_encode([
    'configuration'=>$data,'post'=>(new App\Http\Resources\User\Timeline\TimelineResource($post))->resolve(),
], JSON_THROW_ON_ERROR));
