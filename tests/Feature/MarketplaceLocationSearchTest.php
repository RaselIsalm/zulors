<?php

namespace Tests\Feature;

use App\Enums\Category\CategoryStatus;
use App\Enums\Category\CategoryType;
use App\Enums\Product\ProductApproval;
use App\Enums\Product\ProductStatus;
use App\Enums\User\UserRole;
use App\Enums\User\UserStatus;
use App\Enums\User\UserType;
use App\Models\Category;
use App\Models\MarketplaceLocation;
use App\Models\Product;
use App\Models\User;
use App\Services\Marketplace\MarketplaceLocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MarketplaceLocationSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_marketplace_location_filters_match_only_the_selected_area(): void
    {
        $owner = $this->createUser();
        $category = $this->createCategory();

        $halishahar = $this->createProduct($owner, $category, [
            'division_code' => 'BD20',
            'district_code' => 'BD2015',
            'area' => 'Halishahar',
            'area_normalized' => 'halishahar',
        ]);
        $patiya = $this->createProduct($owner, $category, [
            'title' => 'Patiya phone',
            'division_code' => 'BD20',
            'district_code' => 'BD2015',
            'upazila_code' => 'BD20150061',
            'area' => 'Patiya town',
            'area_normalized' => 'patiya town',
        ]);
        $dhaka = $this->createProduct($owner, $category, [
            'title' => 'Dhaka phone',
            'division_code' => 'BD30',
            'district_code' => 'BD3026',
            'upazila_code' => 'BD30260014',
        ]);

        $districtResults = Product::listable()->filter(['district_code' => 'BD2015'])->pluck('id')->all();
        $areaResults = Product::listable()->filter([
            'district_code' => 'BD2015',
            'area' => 'HALISHAHAR',
        ])->pluck('id')->all();
        $areaSuggestions = app(MarketplaceLocationService::class)->suggestions('BD2015', null, 'Hali');

        $this->assertEqualsCanonicalizing([$halishahar->id, $patiya->id], $districtResults);
        $this->assertSame([$halishahar->id], $areaResults);
        $this->assertSame('Halishahar', $areaSuggestions[0]['value']);
        $this->assertNotContains($dhaka->id, $districtResults);
    }

    public function test_marketplace_keyword_search_can_find_products_by_location_name_or_postal_code(): void
    {
        $owner = $this->createUser();
        $category = $this->createCategory();
        $product = $this->createProduct($owner, $category, [
            'title' => 'Handmade item',
            'division_code' => 'BD20',
            'district_code' => 'BD2015',
            'area' => 'Halishahar',
            'area_normalized' => 'halishahar',
            'postal_code' => '4216',
        ]);
        $this->createProduct($owner, $category, [
            'title' => 'Dhaka phone',
            'division_code' => 'BD30',
            'district_code' => 'BD3026',
            'upazila_code' => 'BD30260014',
        ]);

        $areaMatches = Product::listable()->filter(['query' => 'Halishahar'])->pluck('id')->all();
        $postalMatches = Product::listable()->filter(['query' => '4216'])->pluck('id')->all();
        $districtMatches = Product::listable()->filter(['query' => 'Chattogram'])->pluck('id')->all();

        $this->assertSame([$product->id], $areaMatches);
        $this->assertSame([$product->id], $postalMatches);
        $this->assertSame([$product->id], $districtMatches);
    }

    public function test_location_catalog_has_all_eight_bangladesh_divisions(): void
    {
        $this->assertSame(8, MarketplaceLocation::query()->where('type', 'division')->count());
        $this->assertDatabaseHas('marketplace_locations', [
            'code' => 'BD20',
            'type' => 'division',
            'name_en' => 'Chattogram',
            'name_bn' => 'চট্টগ্রাম',
        ]);
    }

    public function test_location_apis_return_cascaded_choices_and_area_suggestions(): void
    {
        $buyer = $this->createUser();
        $category = $this->createCategory();
        $this->createProduct($buyer, $category, [
            'division_code' => 'BD20',
            'district_code' => 'BD2015',
            'area' => 'Halishahar',
            'area_normalized' => 'halishahar',
        ]);
        Sanctum::actingAs($buyer);

        $this->getJson('/api/marketplace/locations?type=division')
            ->assertOk()
            ->assertJsonFragment(['code' => 'BD20', 'label' => 'Chattogram']);

        $this->getJson('/api/marketplace/locations?type=district&parent_code=BD20')
            ->assertOk()
            ->assertJsonFragment(['code' => 'BD2015', 'parent_code' => 'BD20']);

        $this->getJson('/api/marketplace/locations/areas?district_code=BD2015&query=Hali')
            ->assertOk()
            ->assertJsonPath('data.0.value', 'Halishahar');

        $this->getJson('/api/marketplace/locations/areas?district_code=BD2015&upazila_code=BD30260014&query=Hali')
            ->assertUnprocessable();
    }

    public function test_marketplace_api_combines_keyword_and_strict_location_filters(): void
    {
        $buyer = $this->createUser();
        $category = $this->createCategory();
        $this->createProduct($buyer, $category, [
            'title' => 'Halishahar phone',
            'division_code' => 'BD20',
            'district_code' => 'BD2015',
            'area' => 'Halishahar',
            'area_normalized' => 'halishahar',
        ]);
        $this->createProduct($buyer, $category, [
            'title' => 'Patiya phone',
            'division_code' => 'BD20',
            'district_code' => 'BD2015',
            'upazila_code' => 'BD20150061',
            'area' => 'Patiya town',
            'area_normalized' => 'patiya town',
        ]);
        $this->createProduct($buyer, $category, [
            'title' => 'Dhaka phone',
            'division_code' => 'BD30',
            'district_code' => 'BD3026',
            'upazila_code' => 'BD30260014',
        ]);
        Sanctum::actingAs($buyer);

        $this->postJson('/api/marketplace/products', [
            'filter' => [
                'query' => 'phone',
                'district_code' => 'BD2015',
            ],
        ])
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['title' => 'Halishahar phone'])
            ->assertJsonFragment(['title' => 'Patiya phone'])
            ->assertJsonMissing(['title' => 'Dhaka phone']);

        $this->postJson('/api/marketplace/products', [
            'filter' => [
                'division_code' => 'BD20',
                'district_code' => 'BD3026',
            ],
        ])->assertUnprocessable();

        $this->postJson('/api/marketplace/products', [
            'filter' => ['query' => 'Phone Chittagong'],
        ])->assertOk()
            ->assertJsonFragment(['title' => 'Halishahar phone'])
            ->assertJsonFragment(['title' => 'Patiya phone'])
            ->assertJsonMissing(['title' => 'Dhaka phone']);
    }

    public function test_marketplace_query_matches_city_and_product_terms_across_fields(): void
    {
        $buyer = $this->createUser();
        $category = $this->createCategory();
        $newYork = $this->createProduct($buyer, $category, [
            'title' => 'Laptop computer',
            'country_code' => 'US',
            'city' => 'New York',
        ]);
        $this->createProduct($buyer, $category, [
            'title' => 'Laptop computer',
            'country_code' => 'US',
            'city' => 'Boston',
        ]);
        Sanctum::actingAs($buyer);

        $this->postJson('/api/marketplace/products', [
            'filter' => ['query' => 'New York Laptop', 'country_code' => 'US'],
        ])->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonFragment(['title' => $newYork->title]);
    }

    public function test_location_query_parser_handles_multiword_names_and_conflicting_places(): void
    {
        $locations = app(MarketplaceLocationService::class);

        $coxBazar = $locations->parseProductQuery("Phone Cox's Bazar");
        $chattogramDivision = $locations->parseProductQuery('Chittagong Division laptop');
        $conflicting = $locations->parseProductQuery('Dhaka Chattogram phone');

        $this->assertSame('phone', $coxBazar['query']);
        $this->assertSame('BD2030', $coxBazar['location']['district']);
        $this->assertSame('BD20', $chattogramDivision['location']['division']);
        $this->assertArrayNotHasKey('district', $chattogramDivision['location']);
        $this->assertSame('laptop', $chattogramDivision['query']);
        $this->assertTrue($conflicting['location_conflict']);
    }

    public function test_relevance_ranked_search_uses_a_stable_cursor_between_pages(): void
    {
        $buyer = $this->createUser();
        $category = $this->createCategory();
        $expectedIds = [];

        foreach (range(1, 5) as $number) {
            $expectedIds[] = $this->createProduct($buyer, $category, [
                'title' => "Phone model {$number}",
                'description' => 'A popular device',
            ])->id;
        }
        foreach (range(1, 9) as $number) {
            $expectedIds[] = $this->createProduct($buyer, $category, [
                'title' => "Generic device {$number}",
                'description' => 'A phone for daily use',
            ])->id;
        }
        Sanctum::actingAs($buyer);

        $firstPage = $this->postJson('/api/marketplace/products', ['filter' => ['query' => 'phone']])
            ->assertOk()->json('data');
        $this->assertCount(12, $firstPage);
        $this->assertStringStartsWith('Phone model', $firstPage[0]['title']);
        $this->assertMatchesRegularExpression('/^\d+:\d+$/', $firstPage[11]['cursor']);

        $secondPage = $this->postJson('/api/marketplace/products', [
            'filter' => ['query' => 'phone', 'cursor' => $firstPage[11]['cursor']],
        ])->assertOk()->json('data');

        $returnedIds = array_merge(array_column($firstPage, 'id'), array_column($secondPage, 'id'));
        $this->assertCount(14, $returnedIds);
        $this->assertCount(14, array_unique($returnedIds));
        $this->assertEqualsCanonicalizing($expectedIds, $returnedIds);
    }

    public function test_legacy_marketplace_address_backfill_only_writes_a_confident_district_match(): void
    {
        $owner = $this->createUser();
        $category = $this->createCategory();
        $legacy = $this->createProduct($owner, $category, [
            'address' => 'Halishahar, Chittagong, Bangladesh',
            'division_code' => null,
            'district_code' => null,
            'upazila_code' => null,
            'area' => null,
            'area_normalized' => null,
        ]);

        Artisan::call('marketplace:backfill-locations', ['--apply' => true]);

        $legacy->refresh();
        $this->assertSame('BD20', $legacy->division_code);
        $this->assertSame('BD2015', $legacy->district_code);
        $this->assertSame('Halishahar', $legacy->area);
        $this->assertSame('halishahar', $legacy->area_normalized);
    }

    private function createUser(): User
    {
        static $number = 0;
        $number++;
        $username = 'market-location-' . $number;

        return User::query()->create([
            'first_name' => 'Market',
            'last_name' => 'Tester',
            'username' => $username,
            'caption' => '@' . $username,
            'email' => $username . '@example.test',
            'phone' => '',
            'website' => '',
            'bio' => '',
            'country' => 'BD',
            'city' => null,
            'birth_day' => null,
            'birth_month' => null,
            'birth_year' => null,
            'age' => null,
            'gender' => 'male',
            'last_active' => now()->timestamp,
            'language' => 'en',
            'avatar' => null,
            'cover' => null,
            'verified' => false,
            'tips' => [],
            'email_verified_at' => now(),
            'password' => Hash::make('password'),
            'role' => UserRole::USER,
            'theme' => 'light',
            'publications_count' => 0,
            'followers_count' => 0,
            'following_count' => 0,
            'status' => UserStatus::ACTIVE,
            'type' => UserType::AUTHOR,
        ]);
    }

    private function createCategory(): Category
    {
        return Category::query()->create([
            'localization' => ['en' => 'Marketplace test items'],
            'parent_id' => null,
            'categorizable_type' => CategoryType::PRODUCT,
            'depth' => 1,
            'status' => CategoryStatus::ACTIVE,
        ]);
    }

    private function createProduct(User $owner, Category $category, array $overrides = []): Product
    {
        static $number = 0;
        $number++;

        return Product::query()->create(array_merge([
            'user_id' => $owner->id,
            'title' => 'Marketplace test phone ' . $number,
            'category_id' => $category->id,
            'description' => 'A location search test product',
            'stock_quantity' => 4,
            'status' => ProductStatus::ACTIVE,
            'price' => 100,
            'discount' => 0,
            'address' => null,
            'views_count' => 0,
            'contacts_count' => 0,
            'bookmarks_count' => 0,
            'last_contacted_at' => now(),
            'currency' => 'BDT',
            'approval' => ProductApproval::APPROVED,
            'type' => 'physical',
            'condition' => 'new',
        ], $overrides));
    }
}
