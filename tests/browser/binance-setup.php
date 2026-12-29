<?php
$app = require __DIR__.'/ad-builder-bootstrap.php';
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$root = getenv('AD_BUILDER_TEST_DIR');
foreach (['sessions', 'local', 'public'] as $directory) if (! is_dir("$root/$directory")) mkdir("$root/$directory", 0700, true);
$owner = Tests\Support\AdBuilderFixtures::createUser('binance-browser-owner');
$reviewer = Tests\Support\AdBuilderFixtures::createUser('binance-browser-reviewer');
$reviewer->update(['role' => App\Enums\User\UserRole::ADMIN]);
$owner->wallet()->firstOrCreate([], ['currency' => 'USD', 'balance' => 0, 'wallet_number' => 'BINANCE-BROWSER']);
$settings = app(App\Settings\Acquiring\BinanceSettings::class);
$settings->binance_status = true;
$settings->binance_address = '0x'.str_repeat('1', 40);
$settings->binance_coin = 'USDT';
$settings->binance_usd_rate = '1';
$settings->save();
file_put_contents($root.'/binance.json', json_encode(['owner' => $owner->id, 'reviewer' => $reviewer->id]));
