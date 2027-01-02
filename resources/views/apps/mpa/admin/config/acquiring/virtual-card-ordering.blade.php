@extends('adminLayout::index')

@section('pageContent')
    @php($linked = $config['funding'] === 'linked')
    <x-page-title :titleText="__('virtual_cards.advanced')" />
    <div class="max-w-4xl space-y-6 text-lab-pr">
        @include('admin::config.acquiring.virtual-card-nav')
        @include('admin::config.acquiring.virtual-card-access')
        <form class="space-y-4 rounded-xl border border-bord-pr bg-bg-pr p-4" method="post" action="{{ route('admin.acquiring.virtual-cards.update') }}">
            @csrf
            <input type="hidden" name="mode" value="{{ $mode }}">
            <input type="hidden" name="return_to" value="ordering">
            @if (session('virtual_cards_saved')) <p role="status">{{ session('virtual_cards_saved') }}</p> @endif
            @if (session('virtual_cards_setup_hint')) <p>{{ session('virtual_cards_setup_hint') }}</p> @endif
            @if ($errors->any())
                <div role="alert" class="rounded-lg border border-bord-pr p-3">
                    @foreach ($errors->all() as $message) <p>{{ $message }}</p> @endforeach
                </div>
            @endif
            <nav class="flex flex-wrap items-center gap-2" aria-label="{{ __('virtual_cards.provider_mode') }}">
                @foreach ($modes as $option)
                    <a class="rounded-lg border border-bord-pr px-4 py-2 {{ $option === $mode ? 'bg-fill-qt font-medium' : 'text-lab-sc' }}"
                        href="{{ route('admin.acquiring.virtual-cards.ordering', ['mode' => $option]) }}" @if ($option === $mode) aria-current="page" @endif>
                        {{ __('virtual_cards.mode_'.$option) }}
                    </a>
                @endforeach
                <span class="text-par-s text-lab-sc">{{ __('virtual_cards.active_mode', ['mode' => __('virtual_cards.mode_'.$activeMode)]) }}</span>
            </nav>
            <dl class="grid grid-cols-2 gap-2 text-par-s" aria-label="{{ __('virtual_cards.ordering_requirements', ['mode' => $mode]) }}">
                @foreach (collect($state)->except('order_blocker') as $key => $value)
                    <dt>{{ str_replace('_', ' ', ucfirst($key)) }}</dt>
                    <dd>{{ is_bool($value) ? ($value ? 'Yes' : 'No') : $value }}</dd>
                @endforeach
            </dl>
            @if ($mode === $activeMode && !$state['ordering'])
                <div class="space-y-1 rounded-lg border border-bord-pr bg-fill-fv p-3 text-par-s" role="status">
                    <p class="font-medium">{{ __('virtual_cards.orders_currently_paused') }}</p>
                    <p>{{ __(match (true) {
                        $config['funding'] === 'linked' && !$state['funding_allowed'] => 'virtual_cards.linked_policy_disabled',
                        $config['funding'] === 'reserved' && !$state['funding_allowed'] => 'virtual_cards.remote_required',
                        !$state['provider_ready'] && in_array($state['provider'], ['issuer_limit_mode_conflict', 'issuer_limits_missing', 'remote_setup_missing'], true)
                            => 'virtual_cards.'.$state['provider'],
                        !$state['enabled'] => 'virtual_cards.enable_after_setup',
                        default => 'virtual_cards.ordering_status_help',
                    }) }}</p>
                </div>
            @endif
            <label class="block">{{ __('virtual_cards.funding') }}
                <select name="funding" class="block w-full rounded-lg border border-bord-pr bg-fill-fv p-2">
                    @foreach (['remote', 'linked', 'reserved'] as $method)
                        @continue($method === 'reserved' && $config['funding'] !== 'reserved' && !config("issuing.$mode.allow_reserved_orders"))
                        <option value="{{ $method }}" @selected($config['funding'] === $method)>{{ __('virtual_cards.funding_'.$method) }}</option>
                    @endforeach
                </select>
            </label>
            <p class="text-par-s">{{ __($config['funding'] === 'linked' ? 'virtual_cards.funding_linked_help' : 'virtual_cards.funding_help') }}</p>
            <div class="space-y-2 rounded-lg border border-bord-pr p-3 text-par-s">
                <p>{{ __('virtual_cards.ordering_requirements', ['mode' => __('virtual_cards.mode_'.$mode)]) }}</p>
                <ul class="list-inside list-disc">
                    @foreach ([
                        __('virtual_cards.client_id').' / '.__('virtual_cards.api_key') => $saved['client_id'] && $saved['api_key'],
                        __('virtual_cards.program') => $config['program'] === 'COMMERCIAL',
                        __('virtual_cards.account_id') => filled($config['account_id']) && $config['account_id'] === config("issuing.$mode.account"),
                        ...($linked ? [] : [__('virtual_cards.members') => $state['has_members']]),
                        __('virtual_cards.webhook_secret') => $saved['webhook_secret'],
                        ...($config['funding'] === 'remote' ? [__('virtual_cards.remote_secret') => $saved['remote_secret']] : []),
                    ] as $requirement => $ready)
                        <li>{{ $requirement }}: {{ __('virtual_cards.requirement_'.($ready ? 'saved' : 'missing')) }}</li>
                    @endforeach
                </ul>
                <p>{{ __('virtual_cards.'.match ($config['funding']) {
                    'remote' => 'save_before_enable',
                    'linked' => 'linked_before_enable',
                    default => 'reserved_before_enable',
                }) }}</p>
                <p>{{ __($linked ? 'virtual_cards.linked_access' : 'virtual_cards.server_help') }}</p>
                <code class="block break-all">ISSUING_{{ strtoupper($mode) }}_COMPANY_ACCOUNT</code>
                <a class="block underline" href="#card-members">{{ __($linked ? 'virtual_cards.restrictions' : 'virtual_cards.members') }}</a>
                @if ($config['funding'] === 'linked')
                    <code>ISSUING_{{ strtoupper($mode) }}_ALLOW_LEGACY_LINKED_ORDERS</code>
                @endif
                <a class="underline" href="{{ route('admin.acquiring.virtual-cards.show', ['mode' => $mode]) }}">{{ __('virtual_cards.settings_title') }}</a>
            </div>
            <label class="flex gap-2">
                <input type="hidden" name="enabled" value="0">
                <input name="enabled" type="checkbox" value="1" @checked($config['enabled'])>
                {{ __('virtual_cards.enable_orders') }}
            </label>
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach (['fee' => 'company_fee_cents', 'limit' => 'company_limit_cents'] as $input => $field)
                    <label class="block">
                        <span class="mb-1 block">{{ __('virtual_cards.admin_'.$input) }}</span>
                        <input class="w-full rounded-lg border border-bord-pr bg-fill-fv p-2 text-lab-pr"
                            name="{{ $input }}" type="number" step="0.01"
                            min="{{ $input === 'limit' ? '0.01' : '0' }}"
                            value="{{ number_format($config[$field] / 100, 2, '.', '') }}" required>
                    </label>
                @endforeach
                <label class="block">
                    <span class="mb-1 block">{{ __('virtual_cards.admin_max_cards') }}</span>
                    <input class="w-full rounded-lg border border-bord-pr bg-fill-fv p-2 text-lab-pr" readonly
                        value="{{ \App\Models\VirtualCard::MAX_OPEN_PER_USER }}">
                </label>
                <label class="block">
                    <span class="mb-1 block">{{ __('virtual_cards.program') }}</span>
                    <select class="w-full rounded-lg border border-bord-pr bg-fill-fv p-2 text-lab-pr" name="program">
                        <option value="">—</option>
                        @foreach (['COMMERCIAL'] as $program)
                            <option value="{{ $program }}" @selected($config['program'] === $program)>{{ $program }}</option>
                        @endforeach
                    </select>
                </label>
                @if ($config['funding'] === 'remote')
                <label class="block">
                    <span class="mb-1 block">{{ __('virtual_cards.remote_secret') }}</span>
                    <input class="w-full rounded-lg border border-bord-pr bg-fill-fv p-2 text-lab-pr"
                        name="remote_secret" type="password" autocomplete="new-password" placeholder="{{ $saved['remote_secret'] ? __('virtual_cards.secret_saved') : '' }}">
                </label>
                @endif
            </div>
            <dl class="space-y-2 text-par-s text-lab-sc">
                <div><dt class="font-medium">{{ __('virtual_cards.webhook_url') }}</dt><dd class="break-all">{{ $webhookUrl }}</dd></div>
                @if ($config['funding'] === 'remote')
                <div><dt class="font-medium">{{ __('virtual_cards.remote_url') }}</dt><dd class="break-all">{{ $remoteUrl }}</dd></div>
                @endif
            </dl>
            <div class="flex flex-wrap gap-2">
                <button class="rounded-lg border border-bord-pr bg-fill-qt px-4 py-2 text-lab-pr" type="submit" name="action" value="save">{{ __('virtual_cards.save') }}</button>
                <button class="rounded-lg border border-bord-pr px-4 py-2" type="submit" name="action" value="check">{{ __('virtual_cards.check_setup', ['mode' => __('virtual_cards.mode_'.$mode)]) }}</button>
            </div>
        </form>
        <section id="card-members" class="space-y-3 rounded-xl border border-bord-pr bg-bg-pr p-4">
            <h2 class="font-medium">{{ __($linked ? 'virtual_cards.restrictions' : 'virtual_cards.members') }} · {{ __('virtual_cards.mode_'.$mode) }}</h2>
            <p class="text-par-s text-lab-sc">{{ __($linked ? 'virtual_cards.restrictions_help' : 'virtual_cards.member_help') }}</p>
            <form class="flex flex-wrap items-end gap-2" method="get" action="{{ route('admin.acquiring.virtual-cards.ordering') }}#card-members">
                <input type="hidden" name="mode" value="{{ $mode }}">
                <label>{{ __('virtual_cards.user_id') }}
                    <input class="block rounded-lg border border-bord-pr bg-fill-fv p-2" name="member" type="number" min="1" required value="{{ request()->integer('member') ?: '' }}">
                </label>
                <button class="rounded-lg border border-bord-pr px-4 py-2" type="submit">{{ __('virtual_cards.member_find') }}</button>
            </form>
            @if (session('virtual_card_member_saved')) <p role="status">{{ session('virtual_card_member_saved') }}</p> @endif
            @if ($member)
                <p class="break-all font-medium">#{{ $member->id }} · {{ $member->name }} · {{ $member->email }}</p>
                @if ($memberIssue && $memberIssue !== 'approval_required') <p>{{ __('virtual_cards.'.$memberIssue) }}</p> @endif
                @if ($state['company_ready'] && ($approved || in_array($memberIssue, ['approval_required', 'access_restricted'], true)))
                    <form class="space-y-3" method="post" action="{{ route('admin.acquiring.virtual-cards.membership') }}">
                        @csrf
                        <input type="hidden" name="mode" value="{{ $mode }}">
                        <input type="hidden" name="account" value="{{ $config['account_id'] }}">
                        <input type="hidden" name="user_id" value="{{ $member->id }}">
                        @unless ($approved)
                            <label class="flex gap-2"><input type="checkbox" name="confirmed" value="1" required>{{ __($linked ? 'virtual_cards.restore_confirm' : 'virtual_cards.member_confirm') }}</label>
                        @endunless
                        <button type="submit" name="decision" value="{{ $approved ? 'revoke' : ($linked ? 'restore' : 'approve') }}" class="rounded-lg border border-bord-pr bg-fill-qt px-4 py-2">
                            {{ __('virtual_cards.'.($approved ? 'member_revoke' : ($linked ? 'restore_access' : 'member_approve'))) }}
                        </button>
                    </form>
                @endif
            @elseif (request()->filled('member'))
                <p role="status">{{ __('virtual_cards.member_missing') }}</p>
            @endif
        </section>
    </div>
@endsection
