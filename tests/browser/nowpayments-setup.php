<?php
$app = require __DIR__.'/ad-builder-bootstrap.php';
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$root = getenv('AD_BUILDER_TEST_DIR');
foreach (['sessions', 'local', 'public'] as $directory) if (! is_dir("$root/$directory")) mkdir("$root/$directory", 0700, true);
$owner = Tests\Support\AdBuilderFixtures::createUser('nowpayments-browser-owner');
$owner->wallet()->firstOrCreate([], ['currency' => 'USD', 'balance' => 0, 'wallet_number' => 'NOWPAYMENTS-BROWSER']);
file_put_contents($root.'/owner', (string) $owner->id);
$s = app(App\Settings\Acquiring\NowPaymentsSettings::class);
$s->nowpayments_status = true;
$s->nowpayments_mode = 'sandbox';
$s->nowpayments_api_key = 'local-dummy';
$s->nowpayments_ipn_secret = 'local-test';
$s->save();
echo route('webhook.nowpayments',[],false);
