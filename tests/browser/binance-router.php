<?php
// Never registered by application routes; loopback and isolated DB checks are mandatory.
if (! in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) { http_response_code(403); exit; }
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$root = realpath(dirname(__DIR__, 2).'/public');
$static = realpath($root.$path);
if ($static && str_starts_with($static, $root.DIRECTORY_SEPARATOR) && is_file($static) && pathinfo($static, PATHINFO_EXTENSION) !== 'php') return false;
$app = require __DIR__.'/ad-builder-bootstrap.php';
Illuminate\Support\Facades\Queue::fake();
Illuminate\Support\Facades\Notification::fake();
$route = Illuminate\Support\Facades\Route::middleware('web')->get('/__binance-test/login/{role}', function (string $role) {
    $fixtures = json_decode(file_get_contents(getenv('AD_BUILDER_TEST_DIR').'/binance.json'), true);
    abort_unless(in_array($role, ['owner', 'reviewer'], true), 404);
    Illuminate\Support\Facades\Auth::loginUsingId($fixtures[$role]);
    return redirect('/wallet');
});
$routes = new Illuminate\Routing\RouteCollection();
$routes->add($route);
foreach ($app['router']->getRoutes() as $existing) if ($existing !== $route) $routes->add($existing);
$routes->refreshNameLookups();
$app['router']->setRoutes($routes);
$request = Illuminate\Http\Request::capture();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
