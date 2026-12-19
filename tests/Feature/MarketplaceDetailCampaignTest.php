<?php

namespace Tests\Feature;

use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Enums\Category\CategoryStatus;
use App\Enums\Category\CategoryType;
use App\Enums\Media\MediaStatus;
use App\Enums\Media\MediaType;
use App\Enums\Product\ProductApproval;
use App\Enums\Product\ProductStatus;
use App\Enums\User\UserRole;
use App\Enums\User\UserStatus;
use App\Enums\User\UserType;
use App\Models\Ad;
use App\Models\Category;
use App\Models\Media;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MarketplaceDetailCampaignTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_detail_delivery_is_opt_in_distinct_and_context_first(): void
    {
        config()->set('ads.campaign_marketplace_detail_placement', true);
        $productOwner = $this->createUser('detail-product-owner');
        $category = $this->createCategory('Electronics');
        $product = $this->createProduct($productOwner, $category);

        $matching = $this->createCampaign('detail-matching', ['electronics'], 'technology');
        collect(range(1, 5))->each(fn ($index) => $this->createCampaign("detail-broad-{$index}", [], null));

        $response = $this->withoutMiddleware()->getJson('/api/ads/marketplace-detail/'.$product->hash_id.'?limit=4')->assertOk();
        $campaigns = $response->json('data');

        $this->assertCount(4, $campaigns);
        $this->assertSame($matching->id, $campaigns[0]['id']);
        $this->assertCount(4, collect($campaigns)->pluck('id')->unique());
        $this->assertCount(4, collect($campaigns)->pluck('delivery_id')->unique());
        $this->assertSame('marketplace_detail', $campaigns[0]['placement']);
        $this->assertNull($campaigns[0]['target_url']);
        $this->assertStringContainsString('/api/ads/click/'.$matching->id.'?placement=marketplace_detail&delivery_id=', $campaigns[0]['click_url']);
        $this->assertSame(4, \App\Models\AdDelivery::query()->where('placement', 'marketplace_detail')->count());

        $click = parse_url($campaigns[0]['click_url']);
        $this->get('/api/ads/click/'.$matching->id.'?placement=marketplace_detail')->assertUnprocessable();
        $this->get('/api/ads/click/'.$matching->id.'?placement=marketplace_detail&delivery_id=00000000-0000-4000-8000-000000000001')->assertNotFound();
        $this->get(($click['path'] ?? '').'?'.($click['query'] ?? ''))->assertRedirect('https://example.com/detail-matching');
        $this->assertDatabaseHas('ad_events', [
            'ad_id' => $matching->id,
            'placement' => 'marketplace_detail',
            'event_type' => 'cta_click',
        ]);
    }

    public function test_marketplace_detail_rejects_missing_and_unlistable_products(): void
    {
        config()->set('ads.campaign_marketplace_detail_placement', true);
        $this->withoutMiddleware()->getJson('/api/ads/marketplace-detail/not-a-real-product')->assertNotFound();

        $owner = $this->createUser('detail-unlistable-owner');
        $product = $this->createProduct($owner, $this->createCategory('Furniture'));
        $product->update(['stock_quantity' => 0]);
        $this->getJson('/api/ads/marketplace-detail/'.$product->hash_id)->assertNotFound();
        $this->assertDatabaseCount('ad_deliveries', 0);
    }

    public function test_marketplace_detail_campaign_api_returns_empty_when_placement_is_disabled(): void
    {
        config()->set('ads.campaign_marketplace_detail_placement', false);

        $this->withoutMiddleware()->getJson('/api/ads/marketplace-detail/not-a-real-product')
            ->assertOk()->assertJsonPath('data', []);
    }

    private function createUser(string $username): User
    {
        return User::query()->create([
            'first_name' => 'Test', 'last_name' => 'User', 'username' => $username,
            'caption' => '@'.$username, 'email' => $username.'@example.com', 'phone' => '',
            'website' => '', 'bio' => '', 'country' => null, 'city' => null,
            'birth_day' => null, 'birth_month' => null, 'birth_year' => null, 'age' => null,
            'gender' => 'male', 'last_active' => now()->timestamp, 'language' => 'en',
            'avatar' => null, 'cover' => null, 'verified' => false, 'tips' => [],
            'email_verified_at' => now(), 'password' => Hash::make('password'),
            'role' => UserRole::USER, 'theme' => 'light', 'publications_count' => 0,
            'followers_count' => 0, 'following_count' => 0, 'status' => UserStatus::ACTIVE,
            'type' => UserType::AUTHOR,
        ]);
    }

    private function createCategory(string $name): Category
    {
        return Category::query()->create([
            'localization' => ['en' => $name], 'parent_id' => null,
            'categorizable_type' => CategoryType::PRODUCT, 'depth' => 1,
            'status' => CategoryStatus::ACTIVE,
        ]);
    }

    private function createProduct(User $owner, Category $category): Product
    {
        return Product::query()->create([
            'user_id' => $owner->id, 'title' => 'Marketplace detail product', 'category_id' => $category->id,
            'description' => 'Product used to test sponsored detail placement.', 'stock_quantity' => 4,
            'status' => ProductStatus::ACTIVE, 'price' => 100, 'discount' => 0, 'address' => null,
            'views_count' => 0, 'contacts_count' => 0, 'bookmarks_count' => 0,
            'last_contacted_at' => now(), 'currency' => 'BDT', 'approval' => ProductApproval::APPROVED,
            'type' => 'physical', 'condition' => 'new',
        ]);
    }

    private function createCampaign(string $username, array $topics, ?string $targetCategory): Ad
    {
        $owner = $this->createUser($username);
        $ad = Ad::query()->create([
            'user_id' => $owner->id, 'title' => ucfirst(str_replace('-', ' ', $username)),
            'content' => 'A sponsored campaign used for Marketplace product detail testing.',
            'cta_type' => 'LEARN_MORE', 'cta_text' => 'Learn more', 'destination_type' => 'external_url',
            'target_url' => 'https://example.com/'.$username, 'status' => AdStatus::PUBLISHED,
            'approval' => AdApproval::APPROVED, 'type' => 'image', 'total_budget' => 100,
            'spent_budget' => 0, 'price_per_view' => 0.01, 'target_topics' => $topics,
            'target_category' => $targetCategory, 'placement_flags' => ['marketplace_detail'],
            'views_count' => 0, 'clicks_count' => 0,
        ]);

        $ad->media()->create([
            'source_path' => "ads/creatives/{$ad->id}.jpg", 'type' => MediaType::IMAGE,
            'status' => MediaStatus::PROCESSED, 'disk' => 'public', 'extension' => 'jpg',
            'mime' => 'image/jpeg', 'size' => '100', 'metadata' => [],
        ]);

        return $ad;
    }
}
