<?php

namespace Tests\Feature;

use App\Enums\User\UserRole;
use App\Providers\SettingsServiceProvider;
use App\Settings\Acquiring\NowPaymentsSettings;
use App\Settings\VirtualCardSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

final class ProductionAcquiringTest extends TestCase
{
    use RefreshDatabase;

    public function test_production_admin_can_find_and_open_unconfigured_payment_settings(): void
    {
        Http::preventStrayRequests();
        $admin = AdBuilderFixtures::createUser('production-acquiring-admin');
        $admin->update(['role' => UserRole::ROOT]);
        $this->actingAs($admin)->withoutVite();
        $previousEnvironment = $this->app['env'];

        try {
            $this->app['env'] = 'production';
            (new SettingsServiceProvider($this->app))->boot();

            $this->assertTrue(NowPaymentsSettings::available());
            $this->assertTrue(VirtualCardSettings::available());
            $this->assertFalse(config('payment.providers.nowpayments.status'));
            $this->assertFalse(app(VirtualCardSettings::class)->ordering());

            $this->get('/admin/acquiring')->assertOk()
                ->assertSee('NOWPayments')->assertSee('Airwallex Virtual Cards');
            $this->get('/admin/acquiring/edit/nowpayments')->assertOk();
            $this->get('/admin/acquiring/virtual-cards')->assertOk();
            Http::assertNothingSent();
        } finally {
            $this->app['env'] = $previousEnvironment;
        }
    }
}
