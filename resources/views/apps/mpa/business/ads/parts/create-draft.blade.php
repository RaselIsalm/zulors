<a href="{{ route('business.ads.create') }}" class="{{ $class ?? 'ad-button campaign-create-button' }}"
    data-campaign-create aria-label="{{ __('Create campaign') }}">
    @if(!empty($iconOnly) || !empty($withIcon))
        <x-ui-icon name="plus" type="solid" aria-hidden="true" />
    @endif
    @if(empty($iconOnly))
        <span>{{ __('Create campaign') }}</span>
    @endif
</a>
