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
    store_theme_preference(request('theme', 'light'));
    return redirect('/wallet');
});
$routes = new Illuminate\Routing\RouteCollection();
$routes->add($route);
foreach ($app['router']->getRoutes() as $existing) if ($existing !== $route) $routes->add($existing);
$routes->refreshNameLookups();
$app['router']->setRoutes($routes);

Illuminate\Support\Facades\Http::preventStrayRequests();
$api = App\Services\Payment\Drivers\NowPaymentsDriver::API;
Illuminate\Support\Facades\Http::fake([
    $api.'/merchant/coins' => ['selectedCurrencies' => ['USDTBSC', 'BNBBSC', 'USDTTRC20', 'BTC']],
    $api.'/full-currencies' => ['currencies' => [
        ['code' => 'BNBBSC', 'enable' => true, 'available_for_payment' => true],
        ['code' => 'USDTTRC20', 'enable' => true, 'available_for_payment' => true],
        ['code' => 'BTC', 'enable' => true, 'available_for_payment' => true],
        ['code' => 'USDTBSC', 'ticker' => 'usdt', 'network' => 'bsc', 'enable' => true, 'available_for_payment' => true],
    ]],
    $api.'/invoice-payment' => function ($request) {
        $order = json_decode(file_get_contents(getenv('AD_BUILDER_TEST_DIR').'/issued.json'), true);
        return Illuminate\Support\Facades\Http::response([
            'pay_address' => '0x'.str_repeat('Ab12', 10), 'pay_amount' => '19.97837595',
            'expiration_estimate_date' => gmdate('c', time() + 1200),
            'payment_id' => 789, 'order_id' => $order['order_id'], 'price_amount' => $order['price_amount'],
            'price_currency' => 'usd', 'payment_status' => 'waiting', 'pay_currency' => $request['pay_currency'],
        ], 201);
    },
    $api.'/invoice' => function ($request) {
        file_put_contents(getenv('AD_BUILDER_TEST_DIR').'/issued.json', json_encode($request->data()));
        return Illuminate\Support\Facades\Http::response(['id'=>1234,'invoice_url'=>'https://sandbox.nowpayments.io/payment/?iid=1234'],201);
    },
]);
$request = Illuminate\Http\Request::capture();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
