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

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        using: function() {
            Route::get('/up', static function () {
                try {
                    DB::select('select 1 as ok');
                } catch (\Throwable $exception) {
                    report($exception);

                    return response()->json([
                        'status' => 'unavailable',
                        'code' => 'database_unavailable',
                    ], 503, ['Retry-After' => '5']);
                }

                return response()->json(['status' => 'ok']);
            })->name('health');

            Route::prefix(config('app.admin_prefix') ?: 'admin')->middleware('admin-area')->group(base_path('routes/admin/web.php'));
            Route::middleware(['web', 'restrict.ip', 'device.identifier', 'terminator'])->group(base_path('routes/downloads.php'));
            Route::middleware(['web', 'restrict.ip', 'device.identifier', 'terminator'])->group(base_path('routes/social.php'));
            Route::middleware(['web', 'restrict.ip', 'device.identifier', 'terminator'])->group(base_path('routes/document.php'));
            Route::middleware(['web', 'restrict.ip', 'auth', 'user.status', 'device.identifier', 'terminator'])->prefix('business')->group(base_path('routes/business.php'));
            Route::middleware([
                'api',
                App\Http\Middleware\PerformanceServerTimingMiddleware::class,
                'log.request',
                'restrict.ip',
                'device.identifier',
                'terminator',
            ])->prefix('api')->group(base_path('routes/api.php'));
            Route::withoutMiddleware()->group(base_path('routes/webhooks/payment_webhooks.php'));
            Route::withoutMiddleware()->group(base_path('routes/callbacks.php'));
            Route::middleware(['web', 'auth', 'user.status', 'features.status:wallet'])->group(base_path('routes/binance.php'));

            Route::middleware(['web', 'restrict.ip', 'device.identifier', 'terminator'])->group(base_path('routes/web.php'));

        })->withMiddleware(function (Middleware $middleware) {

            $middleware->redirectGuestsTo('auth/login');


            $middleware->alias([
                'user.status' => App\Http\Middleware\UserStatusMiddleware::class,
                'device.identifier' => App\Http\Middleware\DeviceIdentifierMiddleware::class,
                'terminator' => App\Http\Middleware\TerminatingMiddleware::class,
                'restrict.ip' => App\Http\Middleware\RestrictIPAddressMiddleware::class,
                'features.status' => App\Http\Middleware\FeatureStatusMiddleware::class,
                'sided.layout' => App\Http\Middleware\SidedLayoutMiddleware::class,
                'api.key' => App\Http\Middleware\VerifyApiKey::class,
                'admin' => App\Http\Middleware\AdminRoleMiddleware::class,
                'log.request' => App\Http\Middleware\LogRequestMiddleware::class,
            ]);

            $middleware->web(append: [
                App\Http\Middleware\UserLanguageMiddleware::class,
                App\Http\Middleware\UserOnlineMiddleware::class
            ]);

            $middleware->api(append: [
                App\Http\Middleware\UserLanguageMiddleware::class,
                App\Http\Middleware\UserOnlineMiddleware::class
            ]);

            $middleware->statefulApi();

            $middleware->encryptCookies(except: [
                'theme',
                'theme_runtime',
            ]);

            $middleware->trustProxies('*');

            $middleware->group('admin-area', ['web', 'admin']);

        })->withExceptions(function (Exceptions $exceptions) {
            $exceptions->shouldRenderJsonWhen(function (Request $request, Throwable $exception) {
                return $request->is('api/*') || $request->expectsJson();
            });

            $exceptions->render(function (ThrottleRequestsException $exception, Request $request) {
                if(! $request->is('api/*') && ! $request->expectsJson()) {
                    return null;
                }

                $headers = $exception->getHeaders();

                return response()->json([
                    'message' => 'Please wait a moment and try again.',
                    'code' => 'rate_limited',
                    'retry_after' => (int) ($headers['Retry-After'] ?? 0),
                ], 429)->withHeaders($headers);
            });

            $exceptions->render(function (\PDOException $exception, Request $request) {
                if (! $request->is('api/*') && ! $request->expectsJson()) {
                    // Render without Blade, sessions or settings while MySQL is unavailable.
                    $driverCode = (int) ($exception->errorInfo[1] ?? $exception->getCode());
                    if ($request->isMethod('GET') && $request->is('wallet')
                        && in_array($driverCode, [2002, 2003, 2006, 2013], true)) {
                        return response(file_get_contents(resource_path('views/errors/wallet-unavailable.html')), 503, [
                            'Cache-Control' => 'private, no-store',
                            'Retry-After' => '5',
                        ]);
                    }
                    return null;
                }

                $requestId = (string) ($request->header('X-Request-Id') ?: Str::uuid());
                report($exception);

                return response()->json([
                    'message' => 'The service is temporarily unavailable. Please retry shortly.',
                    'code' => 'database_unavailable',
                    'retry_after' => 5,
                    'request_id' => $requestId,
                ], 503, [
                    'Retry-After' => '5',
                    'X-Request-Id' => $requestId,
                ]);
            });

        })->create();
