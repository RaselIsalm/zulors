<form method="POST" action="{{ route('business.ads.drafts.store') }}" data-campaign-create
    x-data="{ submitting: false, approved: false }"
    x-on:submit.prevent="
        if (submitting) return;
        submitting = true;
        const builder = document.querySelector('[data-ad-builder][data-draft-editor]');
        approved = !builder || await new Promise(resolve => builder.dispatchEvent(new CustomEvent('ad-flush', {detail: resolve})));
        if (approved) $el.submit();
        else submitting = false;
    ">
    @csrf
    <input type="hidden" name="creation_token" value="{{ Illuminate\Support\Str::uuid() }}">
    <button type="submit" class="{{ $class ?? 'ad-button campaign-create-button' }}" x-bind:disabled="submitting" aria-label="{{ __('Create campaign') }}">
        @if(!empty($iconOnly))
            <x-ui-icon name="plus" type="line" />
        @else
            {{ __('Create campaign') }}
        @endif
    </button>
</form>
