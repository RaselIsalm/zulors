<?php
if (! in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) { http_response_code(403); exit; }
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$static = realpath(dirname(__DIR__, 2) . '/public' . $path);
if ($static && str_starts_with($static, realpath(dirname(__DIR__, 2) . '/public') . DIRECTORY_SEPARATOR) && is_file($static) && pathinfo($static, PATHINFO_EXTENSION) !== 'php') return false;
$app = require __DIR__ . '/ad-builder-bootstrap.php';
$assetRoute = Illuminate\Support\Facades\Route::get('/__ad-assets/{file}', function ($file) {
    $root = realpath(getenv('AD_BUILDER_TEST_DIR') . '/public');
    $asset = realpath($root . '/' . $file);
    abort_unless($asset && str_starts_with($asset, $root . DIRECTORY_SEPARATOR) && is_file($asset), 404);
    return response()->file($asset);
})->where('file', '.*');
$loginRoute = Illuminate\Support\Facades\Route::middleware('web')->get('/__ad-builder/start', function () {
    $user = Tests\Support\AdBuilderFixtures::createUser('browser-' . bin2hex(random_bytes(5)));
    $user->update(['theme' => request('theme') === 'dark' ? 'dark' : 'light']);
    $user->wallet()->create(['wallet_number' => 'TEST-' . $user->id, 'balance' => 0, 'currency' => 'USD']);
    Illuminate\Support\Facades\Auth::guard('web')->login($user);
    if (request('entry') === 'reels') {
        if (request()->boolean('hls')) {
            // The browser suite shares an isolated database between contexts.
            // Give the earlier MP4 fixtures adaptive sources for the HLS runs.
            App\Models\Media::query()->where('type', 'video')->whereIn('source_path', ['vertical.mp4', 'square.mp4', 'landscape.mp4'])
                ->each(function ($media) {
                    $shape = pathinfo($media->source_path, PATHINFO_FILENAME);
                    $media->update(['metadata' => array_merge($media->metadata ?? [], ['playback' => [
                        'hls' => url("/__ad-assets/$shape-hls/index.m3u8"), 'hls_state' => 'ready',
                    ]])]);
                });
        }
        $author = Tests\Support\AdBuilderFixtures::createUser('reels-' . bin2hex(random_bytes(5)));
        foreach (range(1, max(1, min(150, request()->integer('count', 14)))) as $index) {
            [$shape, $ratio] = match ($index % 3) {
                1 => ['vertical', 9 / 16],
                2 => ['square', 1],
                0 => ['landscape', 16 / 9],
            };
            $post = $author->posts()->create([
                'title' => "Test Reel $index", 'content' => "Test Reel $index",
                'type' => 'video', 'status' => 'active', 'created_at' => now()->subMinutes($index),
            ]);
            $post->media()->create([
                'type' => 'video', 'status' => 'processed', 'disk' => 'public', 'extension' => 'mp4',
                'source_path' => "$shape.mp4", 'thumbnail_path' => "$shape.png", 'thumbnail_disk' => 'public',
                'mime' => 'video/mp4', 'visibility' => 'visible',
                'metadata' => [
                    'duration_seconds' => 4, 'aspect_ratio' => $ratio, 'is_portrait' => $ratio < 1,
                    'caption_tracks' => [['url' => '/__ad-assets/reel-en.vtt', 'language' => 'en']],
                    ...(request()->boolean('hls') ? ['playback' => [
                        'hls' => url("/__ad-assets/$shape-hls/index.m3u8"), 'hls_state' => 'ready',
                    ]] : []),
                ],
            ]);
        }
        return redirect('/');
    }
    if (request('entry') === 'home-feed-startup') {
        foreach (range(1, 3) as $index) {
            $user->posts()->create([
                'title' => "Home feed startup fixture $index",
                'content' => "Home feed startup fixture $index",
                'type' => 'text', 'status' => 'active', 'created_at' => now()->subMinutes($index),
            ]);
        }

        return redirect('/');
    }
    if (request('entry') === 'campaign-relevance') {
        $user->update(['birth_year' => 1990, 'birth_month' => 1, 'birth_day' => 1]);
        $user->adPreference()->create(['personalized_ads' => true, 'consented_at' => now()->subMinute()]);

        return redirect('/explore/posts');
    }
    if (request('entry') === 'campaign-funding') {
        $ad = $user->advertising()->create([
            'campaign_name' => 'Partial funding fixture',
            'status' => App\Enums\Ad\AdStatus::PAUSED,
            'approval' => App\Enums\Ad\AdApproval::APPROVED,
            'pause_reason' => 'insufficient_funds',
            'source_type' => 'creative', 'type' => 'image', 'total_budget' => 10,
            'price_per_view' => .02, 'daily_budget' => 4, 'placement_flags' => ['feed'],
            'billing_policy_version' => App\Services\Ad\FixedViewCampaignBudget::VERSION,
        ]);
        $ad->media()->create(['type' => 'image', 'status' => 'processed', 'disk' => 'public', 'source_path' => 'square.png']);
        $stripe = app(App\Settings\Acquiring\StripeSettings::class);
        $stripe->stripe_status = true;
        $stripe->stripe_secret_key = 'sk_test_browser_fixture';
        $stripe->save();

        return redirect()->route('business.ads.index');
    }
    if (request('entry') === 'campaign-list') {
        return redirect()->route('business.ads.index');
    }
    if (request('entry') === 'admin-bulk') {
        $admin = Tests\Support\AdBuilderFixtures::createUser('browser-bulk-admin-' . bin2hex(random_bytes(5)));
        $admin->update(['role' => App\Enums\User\UserRole::ADMIN, 'theme' => $user->theme]);
        $user->wallet()->update(['balance' => 100]);
        for ($index = 1; $index <= 11; $index++) {
            $ad = $user->advertising()->create([
                'campaign_name' => ($index <= 6 ? 'Bulk selection fixture ' : 'Bulk pagination fixture ') . $index,
                'status' => App\Enums\Ad\AdStatus::PUBLISHED, 'approval' => App\Enums\Ad\AdApproval::PENDING,
                'source_type' => 'creative', 'type' => 'image', 'total_budget' => 10,
                'placement_flags' => ['feed'], 'updated_at' => now()->addSeconds($index),
            ]);
            $ad->media()->create(['type' => 'image', 'status' => 'processed', 'disk' => 'public', 'source_path' => 'square.png']);
        }
        Illuminate\Support\Facades\Auth::guard('web')->login($admin);

        return redirect()->route('admin.ads.index', ['type' => 'in_review', 'search' => 'Bulk selection fixture']);
    }
    for ($index = 1; $index <= min(100, request()->integer('picker')); $index++) {
        $user->posts()->create([
            'title' => "Picker post $index",
            'content' => "Published caption $index",
            'status' => 'active',
            'type' => 'text',
            'views_count' => $index,
            'created_at' => now()->subMinutes($index),
        ]);
    }
    $kind = in_array(request('kind'), ['square', 'portrait', 'landscape', 'vertical', 'video', 'empty'], true) ? request('kind') : 'portrait';
    $placementPreview = request()->boolean('placement_preview');
    $ad = $user->advertising()->create([
        'status' => 'draft', 'title' => $kind === 'empty' ? null : 'A clear offer from Zulors',
        'content' => $kind === 'empty' ? null : str_repeat('সুন্দর অভিজ্ঞতা — a useful offer for our community. ', 10),
        'cta_type' => 'NO_BUTTON', 'cta_text' => 'No Button', 'source_type' => 'creative',
        'type' => $kind === 'video' ? 'video' : 'image', 'total_budget' => $kind === 'empty' ? 0 : 20,
        'price_per_view' => $placementPreview ? 0.01 : 0.05,
        'placement_flags' => $placementPreview ? ['feed', 'reels', 'sidebar'] : ['feed', 'sidebar'], 'objective' => 'awareness',
        ...($placementPreview ? [
            'billing_policy_version' => App\Services\Ad\BangladeshAdBudget::VERSION,
            'daily_budget' => 10, 'duration_days' => 2,
            'cta_type' => 'SEND_MESSAGE', 'cta_text' => 'Send Message', 'destination_type' => 'zulors_message',
            'message_greeting' => 'Ask about the offer.',
        ] : []),
    ]);
    if ($kind !== 'empty') $ad->media()->create([
        'type' => $kind === 'video' ? 'video' : 'image', 'status' => 'processed', 'disk' => 'public',
        'source_path' => $kind === 'video' ? 'vertical.mp4' : "$kind.png",
        'mime' => $kind === 'video' ? 'video/mp4' : 'image/png',
    ]);
    if (request('entry') === 'admin') {
        $admin = Tests\Support\AdBuilderFixtures::createUser('browser-admin-' . bin2hex(random_bytes(5)));
        $admin->update(['role' => App\Enums\User\UserRole::ADMIN, 'theme' => $user->theme]);
        $ad->update(['status' => App\Enums\Ad\AdStatus::PUBLISHED, 'approval' => App\Enums\Ad\AdApproval::PENDING]);
        Illuminate\Support\Facades\Auth::guard('web')->login($admin);

        return redirect()->route('admin.ads.show', $ad);
    }
    return request('entry') === 'edit'
        ? redirect()->route('business.ads.edit', $ad)
        : redirect()->route('business.ads.create');
});
// Put fixture routes ahead of the application's GET catch-all.
$router = $app['router'];
$routes = new Illuminate\Routing\RouteCollection();
$routes->add($assetRoute);
$routes->add($loginRoute);
foreach ($router->getRoutes() as $route) {
    if ($route !== $loginRoute && $route !== $assetRoute) $routes->add($route);
}
$routes->refreshNameLookups();
$router->setRoutes($routes);
$request = Illuminate\Http\Request::capture();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
