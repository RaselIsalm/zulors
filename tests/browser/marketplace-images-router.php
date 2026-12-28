<?php

if (! in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) { http_response_code(403); exit; }
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$static = realpath(dirname(__DIR__, 2).'/public'.$path);
if ($static && str_starts_with($static, realpath(dirname(__DIR__, 2).'/public').DIRECTORY_SEPARATOR) && is_file($static) && pathinfo($static, PATHINFO_EXTENSION) !== 'php') return false;
$app = require __DIR__.'/ad-builder-bootstrap.php';
config(['filesystems.disks.public.round_robin' => true, 'brand.images_watermark_enabled' => false, 'media.queue_connection' => 'sync']);
$asset = Illuminate\Support\Facades\Route::get('/__ad-assets/{file}', function ($file) {
    $root = realpath(getenv('AD_BUILDER_TEST_DIR').'/public');
    $path = realpath($root.'/'.$file);
    abort_unless($path && str_starts_with($path, $root.DIRECTORY_SEPARATOR) && is_file($path), 404);
    return response()->file($path);
})->where('file', '.*');
$start = Illuminate\Support\Facades\Route::middleware('web')->get('/__market-images/start', function () {
    $user = Tests\Support\AdBuilderFixtures::createUser('images-'.bin2hex(random_bytes(5)));
    $user->update(['country' => 'BD']);
    $user->wallet()->create(['wallet_number' => 'TEST-'.$user->id, 'balance' => 0, 'currency' => 'BDT']);
    $category = App\Models\Category::create(['localization' => ['en' => 'Electronics'], 'categorizable_type' => App\Enums\Category\CategoryType::PRODUCT, 'depth' => 1, 'status' => App\Enums\Category\CategoryStatus::ACTIVE]);
    $product = $user->products()->create([
        'title' => 'Marketplace image fixture', 'description' => 'A product for testing the upload and editing workflow.',
        'category_id' => $category->id, 'price' => 100, 'stock_quantity' => 1, 'currency' => 'BDT',
        'status' => App\Enums\Product\ProductStatus::DRAFT, 'country_code' => 'BD', 'division_code' => 'BD20', 'district_code' => 'BD2015',
    ]);
    Illuminate\Support\Facades\Auth::guard('web')->login($user);
    return response()->json(['id' => $product->id]);
});
$router = $app['router'];
$routes = new Illuminate\Routing\RouteCollection();
$routes->add($asset);
$routes->add($start);
foreach ($router->getRoutes() as $route) {
    if ($route !== $start && $route !== $asset) $routes->add($route);
}
$routes->refreshNameLookups();
$router->setRoutes($routes);
$request = Illuminate\Http\Request::capture();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
