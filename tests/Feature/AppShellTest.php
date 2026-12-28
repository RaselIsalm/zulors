<?php
namespace Tests\Feature;

use App\Enums\User\UserStatus;
use App\Support\Bootstrap\RuntimeEmbeds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class AppShellTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_shell_is_account_neutral_and_not_http_cached(): void
    {
        $response = $this->withoutMiddleware()->getJson('/api/bootstrap/app-shell')->assertOk()
            ->assertJsonPath('data.schema', 1)->assertJsonPath('data.auth.status', false)
            ->assertJsonPath('data.auth.user', null);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(json_decode(json_encode(app(RuntimeEmbeds::class)->toArray()), true), $response->json('data.embeds'));
        $this->assertArrayNotHasKey('app_secret', $response->json('data.realtime.reverb'));
    }

    public function test_runtime_switch_disables_packaged_boot_without_changing_legacy_bootstrap(): void
    {
        config(['app.packaged_shell_enabled'=>false]);
        $this->withoutMiddleware()->getJson('/api/bootstrap/app-shell')->assertOk()->assertJsonPath('data.enabled', false);
    }

    public function test_authenticated_shell_and_blocked_session_are_distinct(): void
    {
        $user = AdBuilderFixtures::createUser('shell-viewer');
        $this->actingAs($user)->withoutMiddleware()->getJson('/api/bootstrap/app-shell')->assertOk()
            ->assertJsonPath('data.auth.status', true)->assertJsonPath('data.auth.user.id', $user->id);
        $user->update(['status'=>UserStatus::BLOCKED]);
        $this->getJson('/api/bootstrap/app-shell')->assertForbidden();
    }

    public function test_onboarding_has_an_explicit_same_origin_destination(): void
    {
        $user = AdBuilderFixtures::createUser('shell-onboarding');
        $user->update(['status'=>UserStatus::ONBOARDING]);
        $this->actingAs($user)->withoutMiddleware()->getJson('/api/bootstrap/app-shell')->assertStatus(409)
            ->assertJsonPath('redirect', route('user.onboarding.index', 'profile'));
    }
}
