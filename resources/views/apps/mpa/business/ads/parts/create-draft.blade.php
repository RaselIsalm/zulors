<a href="{{ route('business.ads.create') }}" class="{{ $class ?? 'ad-button campaign-create-button' }}"
    data-campaign-create aria-label="{{ __('Create campaign') }}">
    @if(!empty($iconOnly))
        <x-ui-icon name="plus" type="line" />
    @else
        {{ __('Create campaign') }}
    @endif
</a>
