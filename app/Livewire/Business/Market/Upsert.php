<?php

namespace App\Livewire\Business\Market;

use Throwable;
use App\Rules\X\XRule;
use App\Models\Product;
use Livewire\Component;
use App\Models\Category;
use App\Models\MarketplaceLocation;
use App\Models\MarketplaceImageEditor;
use App\Services\Marketplace\MarketplaceImageService;
use Illuminate\Support\Facades\DB;
use App\Constants\Filesystem;
use App\Support\Views\Flash;
use App\Enums\Media\MediaType;
use Illuminate\Validation\Rule;
use App\Enums\Media\MediaStatus;
use App\Enums\Product\ProductType;
use App\Enums\Product\ProductStatus;
use App\Enums\Product\ProductApproval;
use App\Enums\Product\ProductCondition;
use App\Enums\Category\CategoryType;
use App\Services\Marketplace\MarketplaceLocationService;
use App\Services\World\WorldService;
use App\Actions\Media\DeleteMediaAction;
use App\Actions\Product\DeleteProductAction;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Validator;
use App\Services\Currency\Fiat\FiatCurrencyService;
use App\Services\Filesystem\Upload\ImageUploadService;
use App\Services\Filesystem\RoundRobin\RoundRobinService;
use Livewire\Features\SupportFileUploads\WithFileUploads;

class Upsert extends Component
{
    use WithFileUploads;

    public Product $productData;
    public $categories = [];
    public $currencies = [];
    public $conditions = [];
    public $formData = [];
    public $image = null;
    public $images = [];
    public $productMedia = null;
    public $originalProductMediaIds = [];
    public $upsertType = 'create';
    public $divisions = [];
    public $countries = [];
    public $districts = [];
    public $upazilas = [];
    public $areaSuggestions = [];
    public $shouldDetectLocation = false;
    public $addressPrefix = '';

    public function mount()
    {
        $fiatCurrencyService = app(FiatCurrencyService::class);

        $this->categories = Category::getMarketplaceCategories();
        $this->currencies = $fiatCurrencyService->getPairedCurrencies()->toArray();
        $locationService = app(MarketplaceLocationService::class);
        $this->divisions = $locationService->options('division');
        $this->countries = $locationService->countryOptions();
        $countryCode = $this->productData->country_code
            ?: data_get(me(), 'businessAccount.country')
            ?: me()->country
            ?: 'BD';
        $this->formData = [
            'with_discount' => (empty($this->productData->discount)) ? 'no' : 'yes',
            'title' =>  $this->productData->title,
            'description' => $this->productData->description,
            'currency' => $this->productData->currency,
            'category_id' => $this->productData->category_id,
            'condition' => $this->productData->condition->value,
            'stock_quantity' => $this->productData->stock_quantity,
            'price' => $this->productData->price,
            'discount' => $this->productData->discount,
            'address' => $this->productData->address,
            'media' => $this->productData->media,
            'type' => $this->productData->type->value,
            'division_code' => $this->productData->division_code,
            'district_code' => $this->productData->district_code,
            'upazila_code' => $this->productData->upazila_code,
            'area' => $this->productData->area,
            'postal_code' => $this->productData->postal_code,
            'country_code' => $countryCode,
            'city' => $this->productData->city,
        ];

        if ($this->upsertType === 'create' && ! $this->productData->currency) {
            $this->formData['currency'] = $fiatCurrencyService->getDefaultCurrencyCodeForUser(me());
        }

        // A unique currency such as BDT is a stronger country hint than a stale
        // country left on an unfinished draft. Ambiguous currencies (USD/EUR)
        // never guess a country.
        $currencyCountry = $fiatCurrencyService->getCountryCodeForCurrency((string) $this->formData['currency']);
        if ($currencyCountry && $currencyCountry !== $this->formData['country_code']) {
            $this->formData['country_code'] = $currencyCountry;
            $this->resetLocationFieldsForCountryChange();
        }

        $this->shouldDetectLocation = $this->upsertType === 'create'
            && empty($this->formData['division_code'])
            && empty($this->formData['district_code'])
            && empty($this->formData['upazila_code'])
            && empty($this->formData['city'])
            && empty($this->formData['area'])
            && empty($this->formData['postal_code']);

        if ($this->formData['division_code']) {
            $this->districts = $locationService->options('district', $this->formData['division_code']);
        }
        if ($this->formData['district_code']) {
            $this->upazilas = $locationService->options('upazila', $this->formData['district_code']);
        }

        $this->addressPrefix = trim((string) ($this->formData['address'] ?? ''));
        if ($this->addressPrefix && $this->addressAlreadyContainsStructuredLocation($this->addressPrefix)) {
            $this->addressPrefix = '';
        }
        $this->syncLocationAddress();

        $this->conditions = $this->getProductTypeConditions();
        $this->refreshProductMedia();
        $this->originalProductMediaIds = $this->productMedia->pluck('id')->map(fn ($id) => (int) $id)->all();

        if(empty($this->formData['category_id'])) {
            if(! empty($this->categories)) {
                $this->formData['category_id'] = $this->categories[0]['key'];
            }
        }

        if(empty($this->formData['condition'])) {
            if(! empty($this->conditions)) {
                $this->formData['condition'] = $this->conditions[0]['key'];
            }
        }
    }

    public function updated($propertyName)
    {
        if ($propertyName === 'formData.type') {
            $this->conditions = $this->getProductTypeConditions();
            if (! in_array($this->formData['condition'], collect($this->conditions)->pluck('key')->all(), true)) {
                $this->formData['condition'] = $this->conditions[0]['key'] ?? null;
            }
        }

        if ($propertyName === 'formData.currency') {
            $countryCode = app(FiatCurrencyService::class)->getCountryCodeForCurrency((string) $this->formData['currency']);

            if ($countryCode && $countryCode !== $this->formData['country_code']) {
                $this->formData['country_code'] = $countryCode;
                $this->resetLocationFieldsForCountryChange();
                $this->syncLocationAddress();
            }
        } elseif ($propertyName === 'formData.country_code') {
            $currency = app(FiatCurrencyService::class)->getCurrencyCodeForCountry((string) $this->formData['country_code']);
            if ($currency) {
                $this->formData['currency'] = $currency;
            }

            $this->resetLocationFieldsForCountryChange();
            $this->syncLocationAddress();
        } elseif ($propertyName === 'formData.division_code') {
            $this->districts = $this->formData['division_code']
                ? app(MarketplaceLocationService::class)->options('district', $this->formData['division_code'])
                : [];
            $this->upazilas = [];
            $this->areaSuggestions = [];
            $this->formData['district_code'] = null;
            $this->formData['upazila_code'] = null;
            $this->formData['area'] = '';
            $this->syncLocationAddress();
        } elseif ($propertyName === 'formData.district_code') {
            $this->upazilas = $this->formData['district_code']
                ? app(MarketplaceLocationService::class)->options('upazila', $this->formData['district_code'])
                : [];
            $this->areaSuggestions = [];
            $this->formData['upazila_code'] = null;
            $this->formData['area'] = '';
            $this->syncLocationAddress();
        } elseif ($propertyName === 'formData.upazila_code') {
            $this->formData['area'] = '';
            $this->areaSuggestions = [];
            $this->syncLocationAddress();
        } elseif ($propertyName === 'formData.area') {
            $districtCode = $this->formData['district_code'] ?? null;
            $upazilaCode = $this->formData['upazila_code'] ?? null;
            $area = trim((string) ($this->formData['area'] ?? ''));
            $this->areaSuggestions = $districtCode && mb_strlen($area) >= 2
                ? app(MarketplaceLocationService::class)->suggestions($districtCode, $upazilaCode, $area)
                : [];
            $this->syncLocationAddress();
        } elseif (in_array($propertyName, ['formData.city', 'formData.postal_code'], true)) {
            $this->syncLocationAddress();
        }
    }

    public function applyDetectedLocation(array $location): void
    {
        $validated = Validator::make($location, [
            'country_code' => ['required', 'string', 'size:2', Rule::in(array_column($this->countries, 'code'))],
            'principal_subdivision' => ['nullable', 'string', 'max:120'],
            'city' => ['nullable', 'string', 'max:120'],
            'locality' => ['nullable', 'string', 'max:120'],
            'postcode' => ['nullable', 'string', 'max:20'],
            'administrative' => ['nullable', 'array'],
            'administrative.*.name' => ['nullable', 'string', 'max:120'],
            'administrative.*.level' => ['nullable', 'integer', 'between:1,12'],
            'informative' => ['nullable', 'array'],
            'informative.*.name' => ['nullable', 'string', 'max:120'],
            'informative.*.description' => ['nullable', 'string', 'max:160'],
        ])->validate();

        $countryCode = strtoupper($validated['country_code']);
        $this->formData['country_code'] = $countryCode;
        $currency = app(FiatCurrencyService::class)->getCurrencyCodeForCountry($countryCode);
        if ($currency) {
            $this->formData['currency'] = $currency;
        }

        $locationService = app(MarketplaceLocationService::class);
        $administrative = collect($validated['administrative'] ?? []);
        $namesAtLevel = fn (int $level) => $administrative
            ->where('level', $level)
            ->pluck('name')
            ->filter()
            ->all();

        $this->formData['city'] = MarketplaceLocationService::displayArea(
            (string) ($validated['city'] ?: $validated['locality'] ?: $validated['principal_subdivision'] ?: '')
        ) ?: null;
        $this->formData['postal_code'] = trim((string) ($validated['postcode'] ?? '')) ?: null;

        if ($countryCode === 'BD') {
            $divisionNames = array_values(array_unique([
                ...$namesAtLevel(4),
                $validated['principal_subdivision'] ?? null,
            ]));
            $divisionCode = collect($divisionNames)
                ->map(fn ($name) => $locationService->findCode('division', $name))
                ->first();

            $districtNames = array_values(array_unique([
                ...$namesAtLevel(6),
                $validated['city'] ?? null,
            ]));
            $districtCode = collect($districtNames)
                ->map(fn ($name) => $locationService->findCode('district', $name, $divisionCode))
                ->first();

            $upazilaNames = array_values(array_unique([
                ...$namesAtLevel(8),
                $validated['locality'] ?? null,
            ]));
            $upazilaCode = collect($upazilaNames)
                ->map(fn ($name) => $locationService->findCode('upazila', $name, $districtCode))
                ->first();

            if ($upazilaCode) {
                $upazila = MarketplaceLocation::query()->whereKey($upazilaCode)->first();
                $districtCode ??= $upazila?->parent_code;
            }
            if ($districtCode) {
                $district = MarketplaceLocation::query()->whereKey($districtCode)->first();
                $divisionCode ??= $district?->parent_code;
            }

            $this->formData['division_code'] = $divisionCode;
            $this->formData['district_code'] = $districtCode;
            $this->formData['upazila_code'] = $upazilaCode;
            $this->divisions = $locationService->options('division');
            $this->districts = $divisionCode ? $locationService->options('district', $divisionCode) : [];
            $this->upazilas = $districtCode ? $locationService->options('upazila', $districtCode) : [];

            $locality = MarketplaceLocationService::displayArea((string) ($validated['locality'] ?? ''));
            $sameAsCity = MarketplaceLocationService::normalize($locality)
                === MarketplaceLocationService::normalize($this->formData['city']);
            $sameAsUpazila = $upazilaCode && MarketplaceLocationService::normalize($locality)
                === MarketplaceLocationService::normalize(MarketplaceLocation::query()->whereKey($upazilaCode)->value('name_en'));
            $informativeArea = collect($validated['informative'] ?? [])->first(
                fn ($item) => preg_match('/suburb|neighbou?rhood|residential area/i', (string) ($item['description'] ?? ''))
            )['name'] ?? null;

            $this->formData['area'] = ! $sameAsCity && ! $sameAsUpazila && $locality
                ? $locality
                : MarketplaceLocationService::displayArea((string) $informativeArea);
        } else {
            $this->formData['division_code'] = null;
            $this->formData['district_code'] = null;
            $this->formData['upazila_code'] = null;
            $this->formData['area'] = MarketplaceLocationService::displayArea((string) ($validated['locality'] ?? '')) ?: '';
            $this->districts = [];
            $this->upazilas = [];
            $this->areaSuggestions = [];
        }

        $districtCode = $this->formData['district_code'] ?? null;
        $area = trim((string) ($this->formData['area'] ?? ''));
        $this->areaSuggestions = $countryCode === 'BD' && $districtCode && mb_strlen($area) >= 2
            ? $locationService->suggestions($districtCode, $this->formData['upazila_code'] ?? null, $area)
            : [];
        $this->syncLocationAddress();
    }

    private function resetLocationFieldsForCountryChange(): void
    {
        $this->formData['division_code'] = null;
        $this->formData['district_code'] = null;
        $this->formData['upazila_code'] = null;
        $this->formData['city'] = null;
        $this->formData['area'] = '';
        $this->formData['postal_code'] = '';
        $this->formData['address'] = '';
        $this->addressPrefix = '';
        $this->districts = [];
        $this->upazilas = [];
        $this->areaSuggestions = [];
    }

    private function syncLocationAddress(): void
    {
        $parts = [
            $this->addressPrefix,
            ...$this->formattedLocationParts(),
        ];
        $seen = [];
        $addressParts = [];

        foreach ($parts as $part) {
            $part = MarketplaceLocationService::displayArea((string) $part);
            $normalized = MarketplaceLocationService::normalize($part);

            if (! $normalized || isset($seen[$normalized])) {
                continue;
            }

            $seen[$normalized] = true;
            $addressParts[] = $part;
        }

        $this->formData['address'] = implode(', ', $addressParts);
    }

    private function formattedLocationParts(): array
    {
        $countryCode = strtoupper((string) ($this->formData['country_code'] ?? ''));
        $isBangladesh = $countryCode === 'BD';
        $hasLocationDetail = ! empty($this->formData['area'])
            || ! empty($this->formData['city'])
            || ! empty($this->formData['division_code'])
            || ! empty($this->formData['district_code'])
            || ! empty($this->formData['upazila_code'])
            || ! empty($this->formData['postal_code']);

        if (! $hasLocationDetail) {
            return [];
        }

        $locationName = fn (?string $code) => $code
            ? MarketplaceLocation::query()->whereKey($code)->value(app()->getLocale() === 'bn' ? 'name_bn' : 'name_en')
            : null;

        return array_filter([
            $this->formData['area'] ?? null,
            $isBangladesh ? $locationName($this->formData['upazila_code'] ?? null) : null,
            $isBangladesh ? $locationName($this->formData['district_code'] ?? null) : null,
            $isBangladesh ? $locationName($this->formData['division_code'] ?? null) : null,
            ! $isBangladesh ? ($this->formData['city'] ?? null) : null,
            $this->formData['postal_code'] ?? null,
            $countryCode ? app(WorldService::class)->getCountryName($countryCode) : null,
        ], fn ($part) => trim((string) $part) !== '');
    }

    private function addressAlreadyContainsStructuredLocation(string $address): bool
    {
        $address = MarketplaceLocationService::normalize($address);
        $codeFields = ['division_code', 'district_code', 'upazila_code'];
        $requiredParts = [];

        foreach ($codeFields as $field) {
            if (! empty($this->formData[$field])) {
                $location = MarketplaceLocation::query()
                    ->whereKey($this->formData[$field])
                    ->first(['name_en', 'name_bn']);
                if ($location) {
                    $requiredParts[] = [$location->name_en, $location->name_bn];
                }
            }
        }

        $scalarFields = ($this->formData['country_code'] ?? null) === 'BD'
            ? ['area', 'postal_code']
            : ['area', 'city', 'postal_code'];

        foreach ($scalarFields as $field) {
            if (! empty($this->formData[$field])) {
                $requiredParts[] = [$this->formData[$field]];
            }
        }

        return $requiredParts !== [] && collect($requiredParts)->every(
            fn ($variants) => collect($variants)->filter()->contains(
                fn ($part) => str_contains($address, MarketplaceLocationService::normalize((string) $part))
            )
        );
    }

    public function updatedImages()
    {
        $this->assertLegacyDraftImageAccess();
        $this->resetValidation('image');
        $this->resetValidation('images');
        $selectedImages = is_array($this->images) ? $this->images : [];

        foreach ($selectedImages as $image) {
            $this->uploadProductImage($image);
        }

        $this->images = [];
        $this->refreshProductMedia();
    }

    private function refreshProductMedia(): void
    {
        $this->productMedia = $this->productData->media()->orderBy('order')->orderBy('id')->get();
        $this->productData->setRelation('media', $this->productMedia);
    }

    public function setProductImageOrder(array $mediaIds): void
    {
        $this->assertLegacyDraftImageAccess();
        $expectedIds = $this->productData->media()->pluck('id')->sort()->values()->all();
        $submittedIds = collect($mediaIds)->map(fn ($id) => (int) $id)->sort()->values()->all();

        if ($expectedIds !== $submittedIds) {
            return;
        }

        foreach (array_values($mediaIds) as $order => $mediaId) {
            $this->productData->media()->whereKey($mediaId)->update(['order' => $order]);
        }

        $this->refreshProductMedia();
    }

    public function render()
    {
        return view('livewire.business.market.upsert');
    }

    public function getRules()
    {
        $rules = [
            'formData.title' => [
                'required',
                'string',
                XRule::join('max', config('marketplace.product.validation.title.max')),
            ],
            'formData.description' => [
                'required',
                'string',
                XRule::join('max', config('marketplace.product.validation.desc.max')),
            ],
            'formData.category_id' => [
                'required', 'integer',
                Rule::exists('categories', 'id')->where('status', 'active')->where('categorizable_type', CategoryType::PRODUCT->value),
            ],
            'formData.type' => ['required', 'string', 'in:digital,physical'],
            'formData.condition' => [
                'required', 'string', Rule::in(collect($this->conditions)->pluck('key')->toArray())
            ],
            'formData.stock_quantity' => ['required', 'integer', 'min:0', XRule::join('max', config('marketplace.product.validation.stock_quantity.max'))],
            'formData.price' => ['required', 'numeric', 'min:0.1', XRule::join('max', config('marketplace.product.validation.price.max'))],
            'formData.currency' => ['required', 'string', Rule::in(array_column($this->currencies, 'key'))],
            'formData.address' => ['nullable', 'string', XRule::join('max', config('marketplace.product.validation.address.max'))],
            'formData.country_code' => ['required', 'string', Rule::in(array_column($this->countries, 'code'))],
            'formData.city' => [$this->formData['country_code'] === 'BD' ? 'nullable' : 'required', 'string', 'max:120'],
            'formData.division_code' => [$this->formData['country_code'] === 'BD' ? 'required' : 'nullable', 'string', Rule::exists('marketplace_locations', 'code')->where('type', 'division')],
            'formData.district_code' => [$this->formData['country_code'] === 'BD' ? 'required' : 'nullable', 'string', Rule::exists('marketplace_locations', 'code')->where('type', 'district')],
            'formData.upazila_code' => ['nullable', 'string', Rule::exists('marketplace_locations', 'code')->where('type', 'upazila')],
            'formData.area' => ['nullable', 'string', 'max:120'],
            'formData.postal_code' => ['nullable', 'string', 'max:20'],
            'images' => ['array'],
            'images.*' => [
                'image',
                XRule::join('mimes', config('marketplace.product.validation.image.mimes')),
                XRule::join('mimetypes', config('marketplace.product.validation.image.mimetypes')),
                XRule::join('max', config('marketplace.product.validation.image.max')),
            ],
        ];

        if($this->formData['with_discount'] == 'yes') {
            $rules['formData.discount'] = ['required', 'numeric', 'between:0.1,100'];
        }

        return $rules;
    }

    public function submitForm(?string $imageEditorToken = null, array $imageKeys = [])
    {
        abort_unless((int) $this->productData->user_id === (int) me()->id, 403);
        if ($imageEditorToken !== null) {
            Validator::make(['keys' => $imageKeys], ['keys' => ['required', 'array', 'min:1'], 'keys.*' => ['required', 'string', 'max:48', 'distinct']])->validate();
        }
        if ($imageEditorToken === null && MarketplaceImageEditor::query()->where('product_id', $this->productData->id)->where('state', 'open')->exists()) {
            $this->addError('images', __('Reload the image gallery before saving.'));
            return;
        }
        if ($imageEditorToken === null && $this->productMedia->isEmpty()) {
            $this->addError('images', __('business/market.validation.image.required'));
            return;
        }

        $this->validate(rules: $this->getRules(), attributes: [
            'formData.title' => __('business/market.form.name'),
            'formData.description' => __('business/market.form.desc'),
            'formData.category_id' => __('business/market.form.category'),
            'formData.type' => __('business/market.form.type'),
            'formData.condition' => __('business/market.form.condition'),
            'formData.stock_quantity' => __('business/market.form.stock_qty'),
            'formData.price' => __('business/market.form.price'),
            'formData.currency' => __('business/market.form.currency'),
            'formData.country_code' => __('business/market.form.country'),
            'formData.city' => __('business/market.form.city'),
            'formData.discount' => __('business/market.form.discount_rate'),
            'formData.division_code' => __('business/market.form.division'),
            'formData.district_code' => __('business/market.form.district'),
            'formData.upazila_code' => __('business/market.form.upazila'),
            'formData.area' => __('business/market.form.area'),
            'formData.postal_code' => __('business/market.form.postal_code'),
            'images' => __('business/market.form.photos'),
            'images.*' => __('business/market.form.photos'),
        ]);

        $isBangladesh = $this->formData['country_code'] === 'BD';
        $district = ! $isBangladesh || MarketplaceLocation::query()->where('code', $this->formData['district_code'])
            ->where('type', 'district')->where('parent_code', $this->formData['division_code'])->exists();
        $upazilaCode = $this->formData['upazila_code'] ?? null;
        $upazila = ! $isBangladesh || ! $upazilaCode || MarketplaceLocation::query()->where('code', $upazilaCode)
            ->where('type', 'upazila')->where('parent_code', $this->formData['district_code'])->exists();

        if (! $district) {
            $this->addError('formData.district_code', __('business/market.validation.location.hierarchy'));
            return;
        }

        if (! $upazila) {
            $this->addError('formData.upazila_code', __('business/market.validation.location.hierarchy'));
            return;
        }

        $area = MarketplaceLocationService::displayArea($this->formData['area'] ?? '');

        $upsertData = [
            'title' => e($this->formData['title']),
            'description' => e($this->formData['description']),
            'category_id' => $this->formData['category_id'],
            'condition' => $this->formData['condition'],
            'stock_quantity' => $this->formData['stock_quantity'],
            'price' => $this->formData['price'],
            'currency' => $this->formData['currency'],
            'address' => e($this->formData['address']),
            'discount' => ($this->formData['with_discount'] == 'yes') ? $this->formData['discount'] : 0,
            'type' => $this->formData['type'],
            'division_code' => $this->formData['division_code'],
            'district_code' => $this->formData['district_code'],
            'upazila_code' => $this->formData['upazila_code'],
            'area' => $area ?: null,
            'area_normalized' => MarketplaceLocationService::normalize($area),
            'postal_code' => trim((string) ($this->formData['postal_code'] ?? '')) ?: null,
            'country_code' => $this->formData['country_code'],
            'city' => MarketplaceLocationService::displayArea($this->formData['city'] ?? '') ?: null,
        ];

        if($this->upsertType == 'create') {
            // Never change status on update. Add once on create.
            // User can change it from overview page.

            $upsertData['status'] = ProductStatus::ACTIVE;
        }

        else if(! $this->productData->approval->isPending()) {
            // Updates are reviewed again so an approved listing cannot be changed after moderation.
            $upsertData['approval'] = ProductApproval::PENDING;
        }

        if ($imageEditorToken !== null) {
            app(MarketplaceImageService::class)->commit($this->productData, $imageEditorToken, $imageKeys, $upsertData, $this->upsertType === 'create');
        } else {
            $this->productData->update($upsertData);
        }

        if (session('market.create_draft_id') === $this->productData->id) {
            session()->forget('market.create_draft_id');
        }

        return redirect()->route('business.market.index')->with('flashMessage', (new Flash(content: __('business/flash.market.product_submitted')))->get());
    }

    public function cancelForm(?string $imageEditorToken = null)
    {
        abort_unless((int) $this->productData->user_id === (int) me()->id, 403);
        if ($imageEditorToken !== null) {
            DB::transaction(function () use ($imageEditorToken) {
                $product = me()->products()->lockForUpdate()->findOrFail($this->productData->id);
                $service = app(MarketplaceImageService::class);
                $editor = $service->editor($product, $imageEditorToken);
                if ($editor->state === 'open') {
                    $service->discard($editor);
                }

                // Cancellation can be retried after the editor was already
                // marked closed. Still remove an unsubmitted create draft.
                if ($this->upsertType === 'create' && $product->status === ProductStatus::DRAFT) {
                    (new DeleteProductAction($product))->execute();
                }
            });
        } else if ($this->upsertType === 'create') {
            DB::transaction(function () {
                $draft = me()->products()->whereKey($this->productData->id)->where('status', ProductStatus::DRAFT)->lockForUpdate()->first();
                if ($draft) {
                    (new DeleteProductAction($draft))->execute();
                }
            });
        }
        if ((int) session('market.create_draft_id') === (int) $this->productData->id) {
            session()->forget('market.create_draft_id');
        }
        return redirect()->route('business.market.index');
    }

    private function getProductTypeConditions()
    {
        if($this->formData['type'] == ProductType::PHYSICAL->value) {
            return ProductCondition::physicalProductConditions();
        }
        else{
            return ProductCondition::digitalProductConditions();
        }
    }

    public function deleteProductImage(int $mediaId)
    {
        $this->assertLegacyDraftImageAccess();
        $productMediaItem = $this->productData->media()->find($mediaId);

        if($productMediaItem) {
            try {
                (new DeleteMediaAction($productMediaItem))->execute();

                $this->refreshProductMedia();
            }

            catch (Throwable $th) {
                $this->addError('image', $th->getMessage());
            }
        }
    }

    public function moveProductImage(int $mediaId, string $direction): void
    {
        $this->assertLegacyDraftImageAccess();
        $media = $this->productMedia->values();
        $index = $media->search(fn ($item) => (int) $item->id === $mediaId);
        $targetIndex = $direction === 'left' ? $index - 1 : $index + 1;

        if ($index === false || ! $media->has($targetIndex)) {
            return;
        }

        $items = $media->all();
        [$items[$index], $items[$targetIndex]] = [$items[$targetIndex], $items[$index]];

        foreach ($items as $order => $item) {
            $item->update(['order' => $order]);
        }

        $this->refreshProductMedia();
    }

    private function assertLegacyDraftImageAccess(): void
    {
        abort_unless((int) $this->productData->user_id === (int) me()->id, 403);
        if ($this->productData->fresh()?->status !== ProductStatus::DRAFT
            || MarketplaceImageEditor::query()->where('product_id', $this->productData->id)->where('state', 'open')->exists()) {
            throw ValidationException::withMessages(['images' => __('Reload the image gallery before modifying photos.')]);
        }
    }

    private function uploadProductImage($image)
    {
        try {
                Validator::make(['image' => $image], [
                    'image' => [
                        'required', 'image',
                        XRule::join('mimes', config('marketplace.product.validation.image.mimes')),
                        XRule::join('mimetypes', config('marketplace.product.validation.image.mimetypes')),
                        XRule::join('max', config('marketplace.product.validation.image.max')),
                    ],
                ], [], ['image' => __('business/market.form.product_image')])->validate();

                $imageUploadService = app(ImageUploadService::class);
                $roundRobinService = app(RoundRobinService::class);

                $imageData = $imageUploadService
                    ->load($image->getRealPath())
                    ->setNamespace(Filesystem::mediaNamespace('products/images'))
                    ->setStorageDisk($roundRobinService->getNextDisk())
                    ->watermark()
                    ->crop(config('marketplace.product.image_width'), config('marketplace.product.image_height'))
                    ->compress()
                    ->upload();

                if($imageData) {
                    $maxOrder = (int) $this->productData->media()->max('order');
                    $this->productData->media()->create([
                        'source_path' => $imageData['image_path'],
                        'disk' => $imageData['disk'],
                        'type' => MediaType::IMAGE,
                        'status' => MediaStatus::PROCESSED,
                        'extension' => $image->getClientOriginalExtension(),
                        'mime' => $image->getClientMimeType(),
                        'size' => $imageData['image_size'],
                        'order' => $maxOrder + 1,
                        'metadata' => []
                    ]);

                }
        }

        catch (ValidationException $e) {
            $this->addError('images', $e->getMessage());
        } catch (Throwable $e) {
            report($e);
            $this->addError('images', __('business/market.validation.image.upload_failed'));
        }
    }
}
