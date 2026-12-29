<fieldset>
    <legend class="ad-field-label"><x-ads.icon name="briefcase-01" type="line" />{{ __('business/ads.form.source_type') }}</legend>
    <div class="ad-options">
        @foreach(['creative' => 'create_new_ad', 'post' => 'boost_post'] as $value => $label)
            @php($selected = $formData['source_type'] === $value)
            <button type="button" class="ad-choice" x-on:click="setSource(@js($value))" x-bind:aria-pressed="String(!$wire.formData.product_mode && $wire.formData.source_type === @js($value))" aria-pressed="{{ $selected ? 'true' : 'false' }}">
                <x-ads.icon :name="$value === 'creative' ? 'image-05' : 'announcement-03'" type="line" class="ad-choice-icon" />
                <span class="ad-choice-text">{{ __('business/ads.form.' . $label) }}<small>{{ __('business/ads.form.' . $label . '_helper') }}</small></span>
                <x-ads.icon name="check-circle" type="line" class="ad-choice-check" />
            </button>
        @endforeach
        @if(config('ads.campaign_product_ads'))
            <button type="button" class="ad-choice" x-on:click="setSource('product')" x-bind:aria-pressed="String(Boolean($wire.formData.product_mode))">
                <x-ads.icon name="shopping-bag-03" type="line" class="ad-choice-icon" />
                {{ __('Promote product') }}
            </button>
        @endif
    </div>
</fieldset>

<div class="ad-campaign-fields">
    <x-ads.picker field="objective" :value="$formData['objective']" :label="__('business/ads.form.objective')" icon="cursor-02"
        :options="collect(__('business/ads.form.objectives'))->reject(fn($label,$key)=>$key === 'engagement' && !config('campaign_delivery.enabled') && ($formData['objective'] ?? '') !== 'engagement')->all()"
        :icons="['traffic' => 'cursor-02', 'message' => 'message-chat-circle', 'booking' => 'calendar-01', 'offer' => 'tag-03', 'awareness' => 'announcement-03', 'lead' => 'user-02']"
        :descriptions="[
            'traffic' => __('Measure visits and CTA clicks.'),
            'message' => __('Measure first conversations started by this ad.'),
            'booking' => __('Measure verified bookings when available.'),
            'offer' => __('Measure verified offer redemptions when available.'),
            'awareness' => __('Measure people reached and video completions.'),
            'lead' => __('Collect contact details in a secure Zulors lead form.'),
        ]" />
</div>

<fieldset class="ad-subsection">
    <legend class="ad-field-label"><x-ads.icon name="grid-01" type="line" />{{ __('business/ads.form.placements') }} *</legend>
    <div class="ad-options ad-placement-options">
        @foreach(\App\Services\Ad\AdDeliveryService::placements() as $placement)
            @php($icon = ['feed' => 'file-02', 'reels' => 'film-02', 'sidebar' => 'layout-alt-02', 'stories' => 'film-02', 'marketplace' => 'shopping-bag-03', 'marketplace_detail' => 'shopping-bag-03', 'jobs' => 'briefcase-01'][$placement])
            <label class="ad-choice">
                <x-ads.icon :name="$icon" type="line" class="ad-choice-icon" />
                <span class="ad-choice-text">
                    <span class="ad-placement-title" id="ad-placement-{{ $placement }}-title">{{ __('business/ads.form.' . $placement) }}</span>
                    @if($placement === 'marketplace_detail')
                        <small id="ad-placement-{{ $placement }}-help">{{ __('Shown below eligible Marketplace product descriptions.') }}</small>
                    @elseif(in_array($placement, ['marketplace', 'jobs'], true))
                        <small id="ad-placement-{{ $placement }}-help">{{ __('Requires an active Zulors listing URL in Content & CTA.') }}</small>
                    @elseif($placement !== 'stories')
                        <small id="ad-placement-{{ $placement }}-help" x-text="placementReady(@js($placement)) ? @js(__('Ready')) : @js(__('Needs a ready creative'))"></small>
                    @endif
                </span>
                <input type="checkbox" name="formData.placement_flags" wire:model="formData.placement_flags" value="{{ $placement }}"
                    aria-labelledby="ad-placement-{{ $placement }}-title" @if($placement !== 'stories') aria-describedby="ad-placement-{{ $placement }}-help" @endif
                    x-bind:disabled="($wire.formData.product_mode && @js($placement !== 'feed'))
                        || (!placementAllowed(@js($placement)) && !$wire.formData.placement_flags.includes(@js($placement)))">
            </label>
        @endforeach
    </div>
    <x-ads.error field="formData.placement_flags" />
</fieldset>
