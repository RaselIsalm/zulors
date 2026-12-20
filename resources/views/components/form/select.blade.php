@props([
    'hasLabel' => true,
    'labelText' => '',
    'name' => '',
    'placeholder' => '',
    'options' => [],
    'errorKey' => null,
    'native' => false,
])
@php($hasError = $errors->has($errorKey ?? $name))
@php($inputId = $attributes->get('id') ?: 'input-' . str_replace('.', '-', $name))

<div class="block">
    @if ($hasLabel)
        <x-form.label :for="$native ? $inputId : null">
            {{ $labelText }}
            @if (!empty($labelTextBrackets))
                <span class="text-lab-sc">({{ $labelTextBrackets }})</span>
            @endif
        </x-form.label>
    @endif


    @if (isset($feedbackInfo))
        <div class="mb-3">
            <x-form.helper-text>
                {{ $feedbackInfo }}
            </x-form.helper-text>
        </div>
    @endif
    <div class="relative">
        @if($native)
            <select name="{{ $name }}" {{ $attributes->merge(['id' => $inputId]) }}
                aria-invalid="{{ $hasError ? 'true' : 'false' }}"
                @if($hasError) aria-describedby="{{ $inputId }}-error" @endif
                class="block w-full h-12 rounded-xl bg-input-pr px-4 text-par-m text-lab-pr border-2 {{ $hasError ? 'border-red-900' : 'border-transparent' }}">
                <option value="">{{ $placeholder }}</option>
                @foreach($options as $option)
                    <option value="{{ $option['key'] }}">{{ $option['value'] }}</option>
                @endforeach
            </select>
        @else
        <div x-data="{
                isOpen: false,
                selected: @entangle($attributes->wire('model')),
                options: {{ json_encode($options) }},
                get selectedLabel() {
                    if (!this.selected) {
                        return '{{ $placeholder }}';
                    }
                    else {
                        const option = this.options.find(opt => opt.key == this.selected);
                        return option ? option.value : '{{ $placeholder }}';
                    }
                }
            }"
            class=" cursor-pointer relative {{ (count($options) < 1) ? 'opacity-60 cursor-default' : '' }}">
            <div @click="isOpen = !isOpen" @click.away="isOpen = false" aria-invalid="{{ $hasError ? 'true' : 'false' }}" class="w-full border-2 {{ $hasError ? 'border-red-900 bg-red-900/5' : 'border-transparent hover:border-brand-900' }} smoothing overflow-hidden rounded-xl bg-input-pr h-12 flex items-center px-4">
                <span class="truncate {{ $hasError ? 'text-[#FF6367]' : 'text-lab-sc' }} text-par-m" x-text="selectedLabel"></span>
                <span class="size-4 {{ $hasError ? 'text-[#FF6367]' : 'text-lab-sc' }} shrink-0 ml-auto">
                    <x-ui-icon name="chevron-selector-vertical" type="solid"></x-ui-icon>
                </span>
            </div>

            @if(count($options))
                <div x-show="isOpen" x-transition class="absolute shadow-md py-2 rounded-2xl top-full left-auto bg-bg-pr/80 backdrop-blur-xs w-full overflow-y-auto max-h-96 z-10">
                    @foreach($options as $option)
                        <div @click="selected = '{{ $option['key'] }}'; isOpen = false" class="border-b border-bord-tr last:border-b-0 px-4 py-2 text-par-m text-lab-sc hover:bg-fill-qt smoothing cursor-pointer">
                            {{ $option['value'] }}
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
        @endif
    </div>

    @if($errors->has($errorKey ?? $name))
        @error($errorKey ?? $name)
            <div class="mt-2" @if($native) id="{{ $inputId }}-error" role="alert" @endif>
                <x-form.valerr>
                    {{ $message }}
                </x-form.valerr>
            </div>
        @enderror
    @endif
</div>
