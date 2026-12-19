<?php
/*
|--------------------------------------------------------------------------
| Zulors - The Zulors Web Application.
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

namespace App\Http\Controllers\Api\User\Market;

use App\Enums\Ad\AdEventType;
use App\Models\Product;
use App\Models\Category;
use App\Models\MarketplaceLocation;
use Illuminate\Http\Request;
use App\Enums\Product\ProductType;
use App\Http\Controllers\Controller;
use App\Enums\Product\ProductCondition;
use App\Traits\Http\Api\SupportsApiResponses;
use App\Http\Resources\User\Market\ProductResource;
use App\Services\Currency\Fiat\FiatCurrencyService;
use App\Http\Resources\User\Market\ProductCollection;
use App\Http\Resources\User\Market\CategoryCollection;
use App\Traits\Http\Controllers\Api\User\Market\ValidatesProductFilters;
use App\Services\Marketplace\MarketplaceLocationService;

class MarketController extends Controller
{
    use SupportsApiResponses, ValidatesProductFilters;

    public function getProducts(Request $request)
    {
        $filterOption = $this->getValidatedFilters($request);

        if (filled($filterOption['query'] ?? null)) {
            $search = app(MarketplaceLocationService::class)->parseProductQuery($filterOption['query']);
            $filterOption['query'] = $search['query'];
            $filterOption['search_location'] = $search['location'];
            $filterOption['location_conflict'] = $search['location_conflict'];

            if ($search['country_code'] && empty($filterOption['country_code'])) {
                $filterOption['country_code'] = $search['country_code'];
            } elseif ($search['country_code'] && $filterOption['country_code'] !== $search['country_code']) {
                $filterOption['location_conflict'] = true;
            }

            foreach (['division', 'district', 'upazila'] as $level) {
                $key = $level === 'upazila' ? 'upazila_code' : $level.'_code';
                $searchedCode = $search['location'][$level] ?? null;

                if ($searchedCode && empty($filterOption[$key])) {
                    $filterOption[$key] = $searchedCode;
                } elseif ($searchedCode && $filterOption[$key] !== $searchedCode) {
                    $filterOption['location_conflict'] = true;
                }
            }
        }

        $searchTerm = trim((string) ($filterOption['query'] ?? ''));
        $cursor = $filterOption['cursor'] ?? null;
        unset($filterOption['cursor']);
        $productsQuery = Product::listable()->filter($filterOption)->withRelations();
        if ($searchTerm !== '') {
            [$rankSql, $rankBindings] = $this->productSearchRank($searchTerm);
            if ($cursor !== null && preg_match('/^(\d+):(\d+)$/', (string) $cursor, $matches)) {
                $rank = (int) $matches[1];
                $id = (int) $matches[2];
                $productsQuery->where(function ($query) use ($rankSql, $rankBindings, $rank, $id) {
                    $query->whereRaw("({$rankSql}) > ? OR (({$rankSql}) = ? AND products.id < ?)", [
                        ...$rankBindings, $rank, ...$rankBindings, $rank, $id,
                    ]);
                });
            } elseif (is_numeric($cursor)) {
                // Accept legacy id cursors while clients transition to ranked cursors.
                $productsQuery->where('products.id', '<', (int) $cursor);
            }
            $productsQuery->orderByRaw($rankSql, $rankBindings)->orderByDesc('products.id');
        } else {
            if (is_numeric($cursor)) $productsQuery->where('products.id', '<', (int) $cursor);
            $productsQuery->latest('products.id');
        }

        $products = $productsQuery->take(12)->get();
        foreach ($products as $product) {
            $rankValue = $searchTerm === '' ? null : $this->productSearchRankValue($product, $searchTerm);
            $product->setAttribute('marketplace_cursor', $searchTerm === '' ? (string) $product->id : $rankValue.':'.$product->id);
        }
        
        return $this->responseSuccess([
            'data' => ProductCollection::make($products)
        ]);
    }

    private function productSearchRank(string $term): array
    {
        $term = mb_strtolower($term);
        $contains = '%'.$term.'%';

        return [
            'CASE WHEN LOWER(products.title) = ? THEN 0 WHEN LOWER(products.title) LIKE ? THEN 1 WHEN LOWER(products.title) LIKE ? THEN 2 WHEN LOWER(products.description) LIKE ? THEN 3 WHEN LOWER(products.area) LIKE ? OR LOWER(products.city) LIKE ? THEN 4 ELSE 5 END',
            [$term, $term.'%', $contains, $contains, $contains, $contains],
        ];
    }

    private function productSearchRankValue(Product $product, string $term): int
    {
        $term = mb_strtolower($term);
        $title = mb_strtolower($product->title ?? '');
        $description = mb_strtolower($product->description ?? '');
        $area = mb_strtolower($product->area ?? '');
        $city = mb_strtolower($product->city ?? '');

        return match (true) {
            $title === $term => 0,
            str_starts_with($title, $term) => 1,
            str_contains($title, $term) => 2,
            str_contains($description, $term) => 3,
            str_contains($area, $term), str_contains($city, $term) => 4,
            default => 5,
        };
    }

    public function getProductData(Request $request, $productId)
    {
        $productData = Product::active()->withRelations()->whereHashId($productId)->first();

	        if($productData) {
	            $isOwnerOrRoot = (me()->isRoot() || me()->id === $productData->user_id);
	            
	            if((! $productData->approval->isApproved() || ! $productData->status->isActive()) && ! $isOwnerOrRoot) {
	                return $this->responseResourceNotFoundError('Product', $productId);
	            }

                $this->recordPromotedProductVisit($request, $productData);

	            return $this->responseSuccess([
                'data' => ProductResource::make($productData)
            ]);
        }

        return $this->responseResourceNotFoundError('Product', $productId);
    }

    private function recordPromotedProductVisit(Request $request, Product $product): void
    {
        $id = $request->string('ad_delivery')->toString();
        if (! config('ads.campaign_product_ads') || ! \Illuminate\Support\Str::isUuid($id)) return;

        \Illuminate\Support\Facades\DB::transaction(function () use ($request, $product, $id) {
            $delivery = \App\Models\AdDelivery::query()->where('delivery_id', $id)
                ->where('user_id', $request->user()->id)->where('placement', 'feed')
                ->where('cta_clicked_at', '>=', now()->subDay())
                ->whereHas('ad', fn ($query) => $query->where('promoted_product_id', $product->id))
                ->lockForUpdate()->first();
            if (! $delivery) return;

            \App\Models\AdEvent::query()->firstOrCreate([
                'delivery_id' => $id, 'event_type' => AdEventType::LANDING_VISIT->value,
            ], [
                'ad_id' => $delivery->ad_id, 'campaign_id' => $delivery->ad_id, 'user_id' => $delivery->user_id,
                'placement' => 'feed', 'device' => 'web',
            ]);
        }, 3);
    }

    public function getCategories(Request $request)
    {
        $categories = Category::active()->marketplace()->take(16)->get();

        return $this->responseSuccess([
            'data' => CategoryCollection::make($categories)
        ]);
    }

    public function getLocations(Request $request, MarketplaceLocationService $locations)
    {
        $data = $request->validate([
            'type' => ['required', 'in:country,division,district,upazila'],
            'parent_code' => ['nullable', 'string', 'max:16'],
        ]);

        if ($data['type'] === 'country') {
            return $this->responseSuccess(['data' => $locations->countryOptions()]);
        }

        $expectedParent = match ($data['type']) {
            'division' => null,
            'district' => 'division',
            'upazila' => 'district',
        };

        if ($expectedParent && empty($data['parent_code'])) {
            return $this->responseSuccess(['data' => []]);
        }

        if ($expectedParent && ! MarketplaceLocation::query()->where('code', $data['parent_code'])->where('type', $expectedParent)->exists()) {
            return $this->responseSuccess(['data' => []]);
        }

        return $this->responseSuccess([
            'data' => $locations->options($data['type'], $data['parent_code'] ?? null),
        ]);
    }

    public function getAreaSuggestions(Request $request, MarketplaceLocationService $locations)
    {
        $data = $request->validate([
            'district_code' => ['required', 'string', 'max:16', 'exists:marketplace_locations,code'],
            'upazila_code' => ['nullable', 'string', 'max:16', 'exists:marketplace_locations,code'],
            'query' => ['required', 'string', 'min:2', 'max:120'],
        ]);

        abort_unless(MarketplaceLocation::query()->where('code', $data['district_code'])->where('type', 'district')->exists(), 422);
        if (! empty($data['upazila_code'])) {
            abort_unless(MarketplaceLocation::query()
                ->where('code', $data['upazila_code'])
                ->where('type', 'upazila')
                ->where('parent_code', $data['district_code'])
                ->exists(), 422);
        }

        return $this->responseSuccess([
            'data' => $locations->suggestions($data['district_code'], $data['upazila_code'] ?? null, $data['query']),
        ]);
    }

    public function bookmark(Request $request)
    {
        $productId = $request->integer('id');

        $productData = Product::listable()->find($productId);

        if ($productData) {
            $bookmarkedStatus = $productData->isBookmarkedBy(me()->id);

            if($bookmarkedStatus) {
                $productData->removeBookmark(me()->id);
            }
            else {
                $productData->addBookmark(me()->id);
            }

            return $this->responseSuccess([
                'data' => [
                    'bookmarked' => (! $bookmarkedStatus)
                ]
            ]);
        }

        else{
            return $this->responseResourceNotFoundError('Product', $productId);
        }
    }

	    public function getMetadata(Request $request)
	    {
	        $fiatCurrencyService = app(FiatCurrencyService::class);
        
        return $this->responseSuccess([
            'data' => [
                'filter' => [
                    'currencies' => $fiatCurrencyService->getPairedCurrencies(),
                    'conditions' => ProductCondition::physicalProductConditions(),
                    'types' =>  ProductType::types(),
                ]
	            ]
	        ]);
	    }

	    public function getBookmarks(Request $request)
	    {
	        $bookmarkedProducts = Product::listable()->whereHas('bookmarks', function ($query) {
	            $query->where('user_id', me()->id);
	        })->withRelations()->latest('id')->take(1000)->get();
	        
	        return $this->responseSuccess([
	            'data' => ProductCollection::make($bookmarkedProducts)
	        ]);
	    }
	}
