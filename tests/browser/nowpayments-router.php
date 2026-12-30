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
$route = Illuminate\Support\Facades\Route::middleware('web')->get('/__nowpayments-test/login', function () {
    Illuminate\Support\Facades\Auth::loginUsingId((int) file_get_contents(getenv('AD_BUILDER_TEST_DIR').'/owner'));
    return redirect('/wallet');
});
$routes = new Illuminate\Routing\RouteCollection();
$routes->add($route);
foreach ($app['router']->getRoutes() as $existing) if ($existing !== $route) $routes->add($existing);
$routes->refreshNameLookups();
$app['router']->setRoutes($routes);

Illuminate\Support\Facades\Http::preventStrayRequests();
Illuminate\Support\Facades\Http::fake([App\Services\Payment\Drivers\NowPaymentsDriver::API.'/invoice' => function ($request) {
    file_put_contents(getenv('AD_BUILDER_TEST_DIR').'/issued.json', json_encode($request->data()));
    return Illuminate\Support\Facades\Http::response(['id'=>1234,'invoice_url'=>'https://sandbox.nowpayments.io/payment/?iid=1234'],201);
}]);
$request = Illuminate\Http\Request::capture();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
