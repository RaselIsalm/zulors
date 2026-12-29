@php($settings = app(\App\Settings\Acquiring\NowPaymentsSettings::class))
<form method="POST" action="{{ route('admin.acquiring.nowpayments.update') }}">
    @csrf
    <div class="mb-8">
        <x-entity.header :avatarUrl="asset(\App\Settings\Acquiring\NowPaymentsSettings::LOGO)"
            :name="\App\Settings\Acquiring\NowPaymentsSettings::NAME" />
    </div>

    <x-form.group>
        <x-form.text-input :labelText="__('nowpayments.api_key')" inputType="password" :isPassword="true"
            name="nowpayments_api_key" autocomplete="new-password">
            <x-slot:feedbackInfo>{{ filled($settings->nowpayments_api_key) ? __('nowpayments.key_saved') : __('nowpayments.sandbox_key') }}</x-slot:feedbackInfo>
        </x-form.text-input>
    </x-form.group>

    <x-form.group>
        <x-form.text-input :labelText="__('nowpayments.ipn_secret')" inputType="password" :isPassword="true"
            name="nowpayments_ipn_secret" autocomplete="new-password">
            <x-slot:feedbackInfo>{{ filled($settings->nowpayments_ipn_secret) ? __('nowpayments.key_saved') : __('nowpayments.sandbox_key') }}</x-slot:feedbackInfo>
        </x-form.text-input>
    </x-form.group>

    <x-form.group>
        <x-form.switcher :labelText="__('admin/config.form.provider_status')" name="status" value="1" :checked="$settings->nowpayments_status" />
        @error('status')
            <x-form.valerr>{{ $message }}</x-form.valerr>
        @enderror
    </x-form.group>

    <x-form.group>
        <div>
            <x-form.label>{{ __('admin/config.form.webhook_endpoint') }}</x-form.label>
            <x-code>{{ route('webhook.nowpayments') }}</x-code>
        </div>
    </x-form.group>

    <x-ui.buttons.pill size="sm" type="submit" :btnText="__('buttons.save_changes')" />
</form>
