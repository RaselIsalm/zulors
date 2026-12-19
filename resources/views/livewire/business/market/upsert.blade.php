<div>
    <form wire:submit.prevent="submitForm" enctype="multipart/form-data">
        @csrf
        <x-accordion.form title="{{ __('business/market.form.base_info') }}">
            <div class="mb-6">
                <x-form.text-input
                    labelText="{{ __('business/market.form.name') }} *"
                    wire:model="formData.title"
                    name="formData.title"
                    placeholder="{{ __('business/market.form.name_placeholder') }}">

                    <x-slot:feedbackInfo>
                        {{ __('business/market.form.name_helper') }}
                    </x-slot:feedbackInfo>
                </x-form.text-input>
            </div>
            <div class="mb-6">
                <x-form.text-input
                    labelText="{{ __('business/market.form.desc') }} *"
                    :asText="true"
                    wire:model="formData.description"
                    name="formData.description"
                    placeholder="{{ __('business/market.form.name_placeholder') }}">

                    <x-slot:feedbackInfo>
                        {{ __('business/market.form.desc_helper') }}
                    </x-slot:feedbackInfo>
                </x-form.text-input>
            </div>
            <div class="mb-6">
                <x-form.select
                    :options="$categories"
                    name="formData.category_id"
                    wire:model="formData.category_id"
                    placeholder="{{ __('business/market.form.category_placeholder') }}"
                labelText="{{ __('business/market.form.category') }} *"></x-form.select>
            </div>
            <div class="mb-6">
                <x-form.radio-group labelText="{{ __('business/market.form.type') }}">
                    <x-form.radio
                            name="formData.type"
                            defaultValue="physical"
                            wire:model.live="formData.type"
                        labelText="{{ __('business/market.form.type_physical') }}">
                    </x-form.radio>
                    <x-form.radio
                            name="formData.type"
                            defaultValue="digital"
                            wire:model.live="formData.type"
                        labelText="{{ __('business/market.form.type_digital') }}">
                    </x-form.radio>
                </x-form.radio-group>

                <div class="block mt-1">
                    <p class="text-cap-l text-lab-sc">
                        {!! __('business/market.form.type_helper') !!}
                    </p>
                </div>
            </div>
            <div class="mb-6">
                <x-form.select
                    :options="$conditions"
                    name="formData.condition"
                    wire:model="formData.condition"
                    placeholder="{{ __('business/market.form.condition_placeholder') }}"
                labelText="{{ __('business/market.form.condition') }} *"></x-form.select>
            </div>
            <div class="mb-6">
                <x-form.text-input
                    labelText="{{ __('business/market.form.stock_qty') }} *"
                    wire:model="formData.stock_quantity"
                    name="formData.stock_quantity"
                    type="number"
                    placeholder="{{ __('business/market.form.stock_qty_placeholder') }}">

                    <x-slot:feedbackInfo>
                        {{ __('business/market.form.stock_qty_helper') }}
                    </x-slot:feedbackInfo>
                </x-form.text-input>
            </div>
        </x-accordion.form>
        <x-accordion.form title="{{ __('business/market.form.price_info') }}">
            <div class="mb-6">
                <x-form.text-input
                    labelText="{{ __('business/market.form.price') }} *"
                    wire:model="formData.price"
                    name="formData.price"
                    placeholder="{{ __('business/market.form.price_placeholder') }}">
                </x-form.text-input>
            </div>
            <div class="mb-6">
                <x-form.select
                        :options="$currencies"
                    wire:model.live="formData.currency"
                        name="formData.currency"
                    labelText="{{ __('business/market.form.currency') }} *">
                </x-form.select>
            </div>
            <div class="mb-6">
                <x-form.radio-group labelText="{{ __('business/market.form.discount') }}">
                    <x-form.radio
                            name="formData.with_discount"
                            wire:model.live="formData.with_discount"
                            defaultValue="no"
                        labelText="{{ __('business/market.form.discount_off') }}">
                    </x-form.radio>
                    <x-form.radio
                            name="formData.with_discount"
                            wire:model.live="formData.with_discount"
                            defaultValue="yes"
                        labelText="{{ __('business/market.form.discount_on') }}">
                    </x-form.radio>
                </x-form.radio-group>
            </div>
            @if($formData['with_discount'] == 'yes')
                <div class="mb-6">
                    <x-form.text-input
                        labelText="{{ __('business/market.form.discount_rate') }} *"
                        wire:model="formData.discount"
                        name="formData.discount"
                        placeholder="{{ __('business/market.form.discount_rate_placeholder') }}">
                        <x-slot:feedbackInfo>
                            {{ __('business/market.form.discount_rate_helper') }}
                        </x-slot:feedbackInfo>
                    </x-form.text-input>
                </div>
            @endif
        </x-accordion.form>
        <x-accordion.form title="{{ __('business/market.form.media_info') }}">
            <label class="mb-1 font-normal block text-lab-pr3 text-par-s">
                {{ __('business/market.form.photos') }} *
            </label>
            <div class="mb-2" x-data="{ previews: [], uploadQueue: [], uploadError: false, uploading: false, chooseFiles(fileList) { const entries = Array.from(fileList).map((file) => ({ file, url: URL.createObjectURL(file) })); if (!entries.length) return; this.uploadQueue.push(...entries); this.previews.push(...entries.map(({ url }) => url)); this.uploadError = false; this.$refs.input.value = ''; this.processUploadQueue(); }, async processUploadQueue() { if (this.uploading || !this.uploadQueue.length) return; this.uploading = true; const batch = this.uploadQueue.splice(0); try { await new Promise((resolve, reject) => $wire.uploadMultiple('images', batch.map(({ file }) => file), resolve, reject)); await $wire.$refresh(); batch.forEach(({ url }) => { URL.revokeObjectURL(url); this.previews = this.previews.filter((preview) => preview !== url); }); } catch (error) { this.uploadError = true; } finally { this.uploading = false; if (this.uploadQueue.length) this.processUploadQueue(); } } }">
                <div class="grid grid-cols-4 gap-2 business-media-grid">
                    <div class="aspect-square">
                        <button x-on:click="$refs.input.click()" x-bind:disabled="uploading" type="button" class="border-2 cursor-pointer border-fill-pr border-dashed size-full rounded-md px-4 text-brand-900 transition-all ease-linear hover:border-brand-900">
                            <span class="flex flex-col items-center justify-center size-full">
                                <span class="size-6 mb-2">
                                    <x-ui-icon name="plus" type="solid"></x-ui-icon>
                                </span>
                                <span class="text-cap-s text-center leading-none ml-1 font-medium">
                                    {{ __('business/market.form.photos_placeholder') }}
                                </span>
                            </span>
                        </button>
                        <input x-ref="input" x-on:change="chooseFiles($event.target.files)" type="file" class="hidden" accept="image/jpeg,image/png,image/webp,image/gif" multiple>
                    </div>

                    <template x-for="(preview, index) in previews" x-bind:key="`${preview}-${index}`">
                        <div class="aspect-square border border-bord-pr rounded-md overflow-hidden">
                            <img class="size-full object-cover" x-bind:src="preview" alt="Selected product image preview">
                        </div>
                    </template>

                    @if($productMedia->isNotEmpty())
                        @foreach($productMedia as $mediaItem)
                            <div class="relative aspect-square border border-bord-pr rounded-md overflow-hidden cursor-pointer smoothing group">
                                <div class="absolute visible sm:invisible inset-0 flex-center gap-2 bg-black/40 z-10 sm:group-hover:visible smoothing">
                                    @if(! $loop->first)
                                        <button type="button" wire:click="moveProductImage({{ $mediaItem->id }}, 'left')" class="rounded-full bg-bg-pr p-2 text-lab-pr" aria-label="Move image earlier"><x-ui-icon name="arrow-left" type="line"></x-ui-icon></button>
                                    @endif
                                    <x-trash-btn wire:click="deleteProductImage({{ $mediaItem->id }})"></x-trash-btn>
                                    @if(! $loop->last)
                                        <button type="button" wire:click="moveProductImage({{ $mediaItem->id }}, 'right')" class="rounded-full bg-bg-pr p-2 text-lab-pr" aria-label="Move image later"><x-ui-icon name="arrow-right" type="line"></x-ui-icon></button>
                                    @endif
                                </div>
                                <img class="size-full object-cover" src="{{ $mediaItem->source_url }}" alt="Image">
                            </div>
                        @endforeach
                    @endif
                </div>
                <p x-show="uploadError" class="mt-2 text-cap-l text-red-600" role="alert">{{ __('business/market.validation.image.upload_failed') }}</p>
            </div>
            <div class="mb-6">
                <p wire:loading wire:target="images" class="mb-2 text-cap-l text-lab-sc">{{ __('business/market.form.uploading_images') }}</p>
                <p class="text-cap-l text-lab-sc">
                    {!! __('business/market.form.photos_helper', ['width' => config('marketplace.product.image_width'), 'height' => config('marketplace.product.image_height')]) !!}
                </p>
                @error('image')
                    <x-form.valerr>
                        {{ $message }}
                    </x-form.valerr>
                @enderror
                @error('images')
                    <x-form.valerr>
                        {{ $message }}
                    </x-form.valerr>
                @enderror
            </div>
        </x-accordion.form>
        <x-accordion.form title="{{ __('labels.additional_info') }}">
            <div class="mb-6" x-data="{
                detecting: false,
                locationAttempted: false,
                locationMessage: '',
                async detectLocation(force = false) {
                    if (this.detecting || (this.locationAttempted && !force)) return;
                    this.locationAttempted = true;

                    if (!navigator.geolocation) {
                        this.locationMessage = @js(__('business/market.form.location_detection_unavailable'));
                        return;
                    }

                    this.detecting = true;
                    this.locationMessage = @js(__('business/market.form.location_detecting'));

                    navigator.geolocation.getCurrentPosition(async (position) => {
                        try {
                            const endpoint = new URL('https://api.bigdatacloud.net/data/reverse-geocode-client');
                            endpoint.searchParams.set('latitude', position.coords.latitude);
                            endpoint.searchParams.set('longitude', position.coords.longitude);
                            endpoint.searchParams.set('localityLanguage', 'en');

                            const response = await fetch(endpoint, { headers: { Accept: 'application/json' } });
                            if (!response.ok) throw new Error('Location lookup failed');
                            const place = await response.json();
                            if (!place.countryCode) throw new Error('No country returned');

                            await $wire.applyDetectedLocation({
                                country_code: place.countryCode,
                                principal_subdivision: place.principalSubdivision || '',
                                city: place.city || '',
                                locality: place.locality || '',
                                postcode: place.postcode || '',
                                administrative: (place.localityInfo?.administrative || []).map((item) => ({
                                    name: item.name || '',
                                    level: Number(item.adminLevel || 0),
                                })),
                                informative: (place.localityInfo?.informative || []).map((item) => ({
                                    name: item.name || '',
                                    description: item.description || '',
                                })),
                            });
                            this.locationMessage = @js(__('business/market.form.location_detected'));
                        } catch (error) {
                            this.locationMessage = @js(__('business/market.form.location_detection_failed'));
                        } finally {
                            this.detecting = false;
                        }
                    }, (error) => {
                        this.detecting = false;
                        this.locationMessage = error.code === 1
                            ? @js(__('business/market.form.location_permission_denied'))
                            : @js(__('business/market.form.location_detection_failed'));
                    }, { enableHighAccuracy: false, timeout: 10000, maximumAge: 300000 });
                }
            }" x-init="if ({{ $shouldDetectLocation ? 'true' : 'false' }} && 'IntersectionObserver' in window) {
                const locationObserver = new IntersectionObserver((entries) => {
                    if (entries.some((entry) => entry.isIntersecting)) {
                        locationObserver.disconnect();
                        detectLocation();
                    }
                }, { threshold: 0.25 });
                locationObserver.observe($refs.locationPrivacy);
            }">
                <h3 class="mb-3 text-par-m font-semibold text-lab-pr2">{{ __('business/market.form.location') }}</h3>
                <div class="mb-4">
                    <x-form.select
                        :options="$countries"
                        name="formData.country_code"
                        wire:model.live="formData.country_code"
                        labelText="{{ __('business/market.form.country') }} *"></x-form.select>
                </div>
                @if($formData['country_code'] === 'BD')
                <div class="mb-4">
                    <x-form.select
                        :options="$divisions"
                        name="formData.division_code"
                        wire:model.live="formData.division_code"
                        placeholder="{{ __('business/market.form.division_placeholder') }}"
                        labelText="{{ __('business/market.form.division') }} *"></x-form.select>
                </div>
                <div class="mb-4" wire:key="marketplace-district-select-{{ $formData['division_code'] ?? 'none' }}">
                    <x-form.select
                        :options="$districts"
                        name="formData.district_code"
                        wire:model.live="formData.district_code"
                        placeholder="{{ __('business/market.form.district_placeholder') }}"
                        labelText="{{ __('business/market.form.district') }} *"></x-form.select>
                </div>
                <div class="mb-4" wire:key="marketplace-upazila-select-{{ $formData['district_code'] ?? 'none' }}">
                    <x-form.select
                        :options="$upazilas"
                        name="formData.upazila_code"
                        wire:model.live="formData.upazila_code"
                        placeholder="{{ __('business/market.form.upazila_placeholder') }}"
                        labelText="{{ __('business/market.form.upazila') }}"></x-form.select>
                </div>
                @else
                <div class="mb-4">
                    <x-form.text-input
                        labelText="{{ __('business/market.form.city') }} *"
                        wire:model.live.debounce.300ms="formData.city"
                        name="formData.city"
                        placeholder="{{ __('business/market.form.city_placeholder') }}"></x-form.text-input>
                </div>
                @endif
                <div class="mb-4">
                    <x-form.text-input
                        labelText="{{ __('business/market.form.area') }}"
                        wire:model.live.debounce.300ms="formData.area"
                        name="formData.area"
                        list="market-area-suggestions"
                        placeholder="{{ __('business/market.form.area_placeholder') }}">
                        <x-slot:feedbackInfo>{{ __('business/market.form.area_helper') }}</x-slot:feedbackInfo>
                    </x-form.text-input>
                    <datalist id="market-area-suggestions">
                        @foreach($areaSuggestions as $suggestion)
                            <option value="{{ $suggestion['value'] }}">{{ $suggestion['label'] }}</option>
                        @endforeach
                    </datalist>
                </div>
                <div class="mb-4">
                    <x-form.text-input
                        labelText="{{ __('business/market.form.postal_code') }}"
                        wire:model.live.debounce.300ms="formData.postal_code"
                        name="formData.postal_code"
                        placeholder="{{ __('business/market.form.postal_code_placeholder') }}"></x-form.text-input>
                </div>
                <p x-ref="locationPrivacy" class="mb-2 text-cap-l text-lab-sc">{{ __('business/market.form.location_hierarchy_helper') }}</p>
                <div class="mb-6 flex flex-wrap items-center gap-x-3 gap-y-1 text-cap-l text-lab-sc">
                    <button type="button" x-on:click="detectLocation(true)" x-bind:disabled="detecting" class="text-brand-900 underline disabled:opacity-60">
                        {{ __('business/market.form.detect_location') }}
                    </button>
                    <span x-show="locationMessage" x-text="locationMessage" role="status" aria-live="polite"></span>
                </div>
            </div>
            <div class="mb-16">
                <x-form.text-input
                    labelText="{{ __('business/market.form.location') }}"
                    wire:model="formData.address"
                    :value="$formData['address']"
                    :isReadonly="true"
                    name="formData.address"
                    placeholder="{{ __('business/market.form.location_placeholder') }}">

                    <x-slot:feedbackInfo>
                        {{ __('business/market.form.location_helper') }}
                    </x-slot:feedbackInfo>
                </x-form.text-input>
            </div>
            <div class="block">
                <div class="business-form-actions mb-6">
                    <x-ui.buttons.pill size="sm" wire:loading.attr="disabled" type="submit" btnText="{{ route_is('business.market.create') ? __('business/market.form.create_button') : __('business/market.form.save_button') }}"></x-ui.buttons.pill>

                    <x-ui.buttons.pill
                        wire:click="cancelForm"
                        variant="danger"
                        size="sm"
                        btnText="{{ __('business/market.form.cancel_button') }}"></x-ui.buttons.pill>
                </div>
                <div class="text-cap-l text-lab-sc">
                    <p class="mb-4">
                        {!! __('business/market.form.tos_agreement') !!}
                    </p>
                    <div class="block">
                        <a target="_blank" href="{{ asset(config('marketplace.document_links.trade_rules')) }}" class="text-brand-900 underline">
                            {{ __('business/market.form.tos_agreement_link') }}
                        </a>
                    </div>
                </div>
            </div>
        </x-accordion.form>
    </form>
</div>
