<div x-cloak x-show="$wire.formData.product_mode" x-data="{
    open: false, query: '', category: '', page: 1, items: [], more: false, busy: false, failed: false,
    async load(page = 1) {
        this.busy = true;
        this.failed = false;
        try {
            const response = await $wire.browseProducts(this.query, Number(this.category), page);
            this.items = response.items;
            this.more = response.more;
            this.page = page;
        } catch {
            this.failed = true;
        } finally {
            this.busy = false;
        }
    },
    async choose(id) {
        this.busy = true;
        this.failed = false;
        try {
            this.open = !(await $wire.chooseProduct(id));
            this.failed = this.open;
        } catch {
            this.failed = true;
        } finally {
            this.busy = false;
        }
    }
}">
    @if($selectedProduct)
        <p class="ad-help" data-selected-product>{{ $selectedProduct->title }}</p>
    @endif
    <button type="button" class="ad-button" id="ad-picker-product_id" x-on:click="open = !open; if (open) load()">
        {{ $selectedProduct ? __('Change product') : __('Choose product') }}
    </button>
    <div x-show="open" class="ad-subsection">
        <div class="ad-field-grid">
            <label>{{ __('Search products') }}
                <input type="search" class="ad-button" maxlength="120" x-model="query" x-on:keydown.enter.stop.prevent="if (!busy) load()">
            </label>
            <label>{{ __('Category') }}
                <select class="ad-button" x-model="category">
                    <option value="">{{ __('All categories') }}</option>
                    @foreach(\App\Models\Product::query()->listable()->where('user_id', me()->id)->with('category')->get()->pluck('category')->filter()->unique('id') as $category)
                        <option value="{{ $category->id }}">{{ $category->category_name }}</option>
                    @endforeach
                </select>
            </label>
        </div>
        <button type="button" class="ad-button" x-bind:disabled="busy" x-on:click="load()">{{ __('Search') }}</button>
        <p role="status" x-show="busy">{{ __('Loading products…') }}</p>
        <p role="alert" x-show="failed">{{ __('Could not load this selection. Try again.') }}</p>
        <p x-show="!busy && !failed && !items.length">{{ __('No eligible products found.') }}</p>
        <div class="ad-options">
            <template x-for="product in items" x-bind:key="product.id">
                <button type="button" class="ad-choice" x-bind:disabled="busy" x-on:click="choose(product.id)">
                    <img x-bind:src="product.image" width="44" height="44" loading="lazy" alt="">
                    <span><strong x-text="product.title"></strong> <small x-text="product.price"></small></span>
                </button>
            </template>
        </div>
        <button type="button" class="ad-button" x-show="page > 1" x-bind:disabled="busy" x-on:click="load(page - 1)">{{ __('Previous') }}</button>
        <button type="button" class="ad-button" x-show="more" x-bind:disabled="busy" x-on:click="load(page + 1)">{{ __('Next') }}</button>
    </div>
    <x-ads.error field="formData.product_id" />
</div>
