@php $settings = app(\App\Settings\Acquiring\NowPaymentsSettings::class); @endphp
<form method="POST" action="{{ route('admin.acquiring.nowpayments.update') }}">
    @csrf
    <div class="mb-8">
        <x-entity.header :avatarUrl="asset(\App\Settings\Acquiring\NowPaymentsSettings::LOGO)"
            :name="\App\Settings\Acquiring\NowPaymentsSettings::NAME" />
    </div>

    <section class="mb-5 space-y-2 rounded-xl border border-bord-pr p-4 text-par-s text-lab-pr">
        @php
            $lastIpn = DB::table('payment_webhook_events')->where('provider','nowpayments')->where('event_type','like','ipn.%')->where('status','processed')->max('processed_at');
            $unresolved = \App\Models\Payment::where('payment_method','nowpayments')->where('status','pending');
            $failedLookups = (clone $unresolved)->whereNotNull('metadata->nowpayments->reconcile_error')->count();
        @endphp
        <strong>{{ strtoupper($settings->nowpayments_mode) }} · {{ $settings->nowpayments_status ? 'Enabled' : 'Disabled' }}</strong>
        <p>Last accepted IPN · {{ $lastIpn ?: 'None recorded' }}</p>
        <p>Pending · {{ $unresolved->count() }} &nbsp; Lookup errors · {{ $failedLookups }}</p>
        @foreach(['live','sandbox'] as $mode)
            <p>{{ ucfirst($mode) }} · {{ !in_array('', $settings->credentials($mode), true) ? 'Keys saved' : 'Keys missing' }}
                · {{ filled($settings->token($mode)) ? 'Lookup token configured' : 'Lookup token missing' }}</p>
        @endforeach
        <a href="{{ route('admin.payments.index', ['np_status'=>'pending']) }}" class="underline">Inspect pending deposits</a>
    </section>
    <p class="mb-3 text-par-s text-lab-sc">The eye shows keys for the active mode. New credentials apply to the selected mode. Verify the store and payout wallet before accepting live funds.</p>
    @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
    @foreach (['nowpayments_api_key' => 'api_key', 'nowpayments_ipn_secret' => 'ipn_secret'] as $field => $label)
        @php($saved = filled($settings->{$field}))
        <x-form.group>
            <div x-data="{
                visible: false, asking: false, busy: false, failed: false, timer: null, version: 0,
                hide() {
                    this.version++;
                    clearTimeout(this.timer);
                    this.visible = this.asking = this.failed = false;
                    if (this.$refs.confirmation) this.$refs.confirmation.querySelector('input').value = '';
                    if (this.$refs.saved) this.$refs.saved.textContent = '';
                },
                async reveal() {
                    const version = ++this.version;
                    this.busy = true;
                    this.failed = false;
                    try {
                        const response = await fetch('{{ route('admin.acquiring.nowpayments.reveal') }}', {
                            method: 'POST', cache: 'no-store', redirect: 'error',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json',
                                'X-CSRF-TOKEN': this.$el.closest('form').elements._token.value },
                            body: JSON.stringify({ field: '{{ $field }}', current_password: this.$refs.confirmation.querySelector('input').value })
                        });
                        if (!response.ok) throw new Error();
                        const data = await response.json();
                        if (version !== this.version) return;
                        this.asking = false;
                        this.visible = true;
                        this.$refs.saved.textContent = data.key;
                        this.timer = setTimeout(() => this.hide(), 15000);
                    } catch {
                        if (version === this.version) this.failed = true;
                    } finally {
                        this.busy = false;
                        if (this.$refs.confirmation) this.$refs.confirmation.querySelector('input').value = '';
                    }
                }
            }" x-on:show-saved-key="if (visible || asking) hide(); else { asking = true; $nextTick(() => $refs.confirmation.querySelector('input').focus()) }"
                x-on:pagehide.window="hide()" x-on:keydown.escape="hide()" x-on:submit.window="hide()">
                <x-form.text-input :labelText="__('nowpayments.'.$label)" inputType="password" type="password" :isPassword="true" :revealSaved="$saved"
                    :name="$field" autocomplete="new-password" :placeholder="$saved ? '••••••••••••' : ''">
                    <x-slot:feedbackInfo>{{ $saved ? __('nowpayments.key_saved') : __('nowpayments.sandbox_key') }}</x-slot:feedbackInfo>
                </x-form.text-input>
                @if ($saved)
                    <div class="mt-2">
                        <div x-ref="confirmation" x-show="asking" style="display:none" x-on:keydown.enter.prevent="if (!busy) reveal()">
                            <x-form.text-input :labelText="__('nowpayments.password')" inputType="password" type="password"
                                id="confirm-{{ $field }}" autocomplete="current-password" />
                            <div class="mt-2 flex gap-2">
                                <x-ui.buttons.pill size="xs" :btnText="__('nowpayments.reveal')" x-on:click="reveal()" x-bind:disabled="busy" />
                                <x-ui.buttons.pill size="xs" :btnText="__('buttons.cancel')" x-on:click="hide()" />
                            </div>
                            <div x-show="failed" role="alert"><x-form.valerr>{{ __('nowpayments.reveal_failed') }}</x-form.valerr></div>
                        </div>
                        <output class="block break-all text-par-m text-lab-pr" x-ref="saved"></output>
                        <x-ui.buttons.pill size="xs" style="display:none" :btnText="__('nowpayments.hide')" x-show="visible" x-on:click="hide()" />
                    </div>
                @endif
            </div>
        </x-form.group>
    @endforeach

    <x-form.group>
        <x-form.text-input :labelText="__('nowpayments.minimum')" inputType="number" type="number"
            name="nowpayments_minimum_usd" min="0.01" step="0.01" :max="$settings->nowpayments_maximum_usd"
            required :value="$settings->minimumUsd()">
            <x-slot:feedbackInfo>{{ __('nowpayments.minimum_help') }}</x-slot:feedbackInfo>
        </x-form.text-input>
    </x-form.group>

    @foreach (['maximum_usd'=>'Maximum Amount (USD)','fixed_charge'=>'Fixed Charge (USD)','percent_charge'=>'Percent Charge (%)'] as $key=>$label)
        <x-form.group>
            <x-form.text-input :labelText="$label" inputType="number" type="number"
                :name="'nowpayments_'.$key" min="0" step="0.01" required :value="$settings->{'nowpayments_'.$key}" />
        </x-form.group>
    @endforeach
    <x-form.group>
        <x-form.label>API Mode</x-form.label>
        <select name="nowpayments_mode" class="block w-full bg-input-pr text-lab-pr px-4 h-12 rounded-xl">
            <option value="sandbox" @selected($settings->nowpayments_mode === 'sandbox')>Sandbox</option>
            <option value="live" @selected($settings->nowpayments_mode === 'live')>Live</option>
        </select>
    </x-form.group>
    <x-form.group>
        <label class="block text-par-s text-lab-pr">Invoice lookup bearer token
            <input type="password" name="lookup_token" autocomplete="new-password" maxlength="8192"
                class="block w-full rounded-xl bg-input-pr px-4 h-12" placeholder="Leave blank to keep the selected mode’s token">
        </label>
        <p class="text-par-s text-lab-sc">Replace the token when it expires. A failed lookup never proves nonpayment.</p>
        <label class="block text-par-s text-lab-pr"><input type="checkbox" name="clear_token" value="1"> Remove the stored lookup token</label>
    </x-form.group>
    <x-form.group>
        <label class="block text-par-s text-lab-pr"><input type="checkbox" name="fixed_rate" value="1" @checked($settings->nowpayments_fixed_rate)> Use fixed rate</label>
        <label class="block text-par-s text-lab-pr"><input type="checkbox" name="fee_by_user" value="1" @checked($settings->nowpayments_fee_by_user)> Customer pays provider fees (enables fixed rate)</label>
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
