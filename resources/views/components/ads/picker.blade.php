@props(['field', 'value', 'label', 'icon', 'options', 'icons' => [], 'descriptions' => [], 'live' => false])
@php($id = 'ad-picker-' . $field)

<div x-data="{
    opened: false,
    field: @js($field),
    labels: @js($options),
    get value() { return this.$wire.formData[this.field] ?? ''; },
    openPicker() {
        this.$refs.dialog.showModal();
        this.opened = true;
        this.$refs.dialog.querySelector('[aria-pressed=true]')?.focus();
    },
    choose(value) {
        if (value !== this.value) {
            if (this.field === 'cta_type' && typeof setCta === 'function') setCta(value);
            else if (this.field === 'destination_type' && typeof setDestination === 'function') setDestination(value);
            else if (this.field === 'objective' && typeof setObjective === 'function') setObjective(value);
            else {
                this.$wire.$set('formData.' + this.field, value, @js($live));
                markDirty();
            }
        }
        this.$refs.dialog.close();
    }
}">
    <label id="{{ $id }}-label" class="ad-field-label" for="{{ $id }}">
        <x-ads.icon :name="$icon" type="line" />
        {{ $label }}
    </label>
    <button type="button" id="{{ $id }}" class="ad-picker-trigger" x-ref="trigger"
        aria-haspopup="dialog" aria-controls="{{ $id }}-dialog" aria-labelledby="{{ $id }}-label {{ $id }}-value"
        aria-expanded="false" x-bind:aria-expanded="opened" x-bind:disabled="Boolean(pendingAction)" x-on:click="openPicker()"
        @error('formData.' . $field) aria-invalid="true" aria-describedby="error-formData.{{ $field }}" @enderror>
        <span id="{{ $id }}-value" x-text="labels[value] ?? @js($label)">
            {{ $options[$value ?? ''] ?? $label }}
        </span>
        <x-ads.icon name="chevron-down" type="solid" />
    </button>
    <x-ads.error :field="'formData.' . $field" />

    <dialog id="{{ $id }}-dialog" class="ad-picker-dialog" x-ref="dialog" wire:ignore.self
        aria-labelledby="{{ $id }}-title"
        x-on:click.self="$el.close()"
        x-on:keydown.escape.stop
        x-on:close="opened = false; $refs.trigger.focus({ preventScroll: true })">
        <div class="ad-picker-panel">
            <div class="ad-picker-header">
                <span class="ad-picker-badge"><x-ads.icon :name="$icon" type="line" /></span>
                <button type="button" class="ad-picker-close" aria-label="{{ __('labels.close') }}"
                    x-on:click="$refs.dialog.close()">
                    <x-ads.icon name="x-close" type="line" />
                </button>
            </div>
            <h3 id="{{ $id }}-title">{{ $label }}</h3>

            <div class="ad-picker-options" role="group" aria-labelledby="{{ $id }}-title">
                @foreach($options as $key => $option)
                    <button type="button" class="ad-picker-option"
                        aria-pressed="{{ ($value ?? '') === $key ? 'true' : 'false' }}"
                        x-bind:aria-pressed="String(value === @js($key))"
                        x-on:click="choose(@js($key))">
                        <x-ads.icon :name="$icons[$key] ?? $icon" type="line" />
                        <span>
                            {{ $option }}
                            @if(isset($descriptions[$key]))
                                <small class="ad-picker-description">{{ $descriptions[$key] }}</small>
                            @endif
                        </span>
                        <span class="ad-picker-indicator" aria-hidden="true">
                            <x-ads.icon name="check-circle" type="line" />
                        </span>
                    </button>
                @endforeach
            </div>
        </div>
    </dialog>
</div>
