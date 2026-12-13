<div class="rounded-3xl bg-fill-fv p-0" wire:poll.15s.visible>
    <div class="rounded-3xl bg-fill-fv p-4 sm:p-6">
        <div class="mb-4 flex flex-col gap-4 sm:flex-row sm:items-start">
            <div class="min-w-0 flex-1">
                <p class="text-par-s text-lab-sc">
                    {{ __('Available ad funds') }}
                </p>
                <h2 class="mt-1 text-4xl font-bold leading-none text-mint sm:text-5xl">
                    {{ $walletSummary['balance']['formatted'] }}
                </h2>
                <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-par-s text-lab-sc">
                    <span>{{ __('business/wallet.cash_balance') }}: {{ $walletSummary['cash_balance']['formatted'] }}</span>
                    @if($rewardProgress)
                        <span>{{ __('business/wallet.reward_balance') }}: {{ $walletSummary['ads_reward_credit']['formatted'] }}</span>
                    @endif
                </div>
                @if($rewardProgress)
                    <p class="mt-2 text-par-s text-lab-sc">
                        {{ __('business/wallet.reward_balance_helper') }}
                    </p>
                @endif
            </div>
            <div class="mt-4 min-w-0 rounded-2xl bg-bg-pr px-3 py-3 sm:mt-0 sm:max-w-xs" x-data="colibriUICode">
                <div class="flex items-start gap-3 sm:text-right">
                    <div class="min-w-0 flex-1">
                        <h4 class="text-par-n font-bold text-lab-pr2 break-all" x-ref="code">{{ $walletData->wallet_number }}</h4>
                        <p class="text-par-s text-lab-sc">
                            {{ __('business/wallet.wallet_number') }}
                        </p>
                    </div>
                    <div class="shrink-0">
                        <x-ui.buttons.icon x-show="! copying" iconName="copy-06" iconType="line" color="muted" x-on:click="copy"></x-ui.buttons.icon>
                        <x-ui.buttons.icon x-show="copying" iconName="check-circle" iconType="line" color="success"></x-ui.buttons.icon>
                    </div>
                </div>
            </div>
        </div>

        @if(array_sum($fixedCampaignTotals) > 0)
            <dl class="mt-4 grid gap-3 rounded-2xl bg-bg-pr p-4 sm:grid-cols-3" aria-label="{{ __('Fixed rate campaigns') }}">
                @foreach(['reserved' => __('Reserved for campaigns'), 'spent' => __('Campaign spend'), 'refunded' => __('Campaign refunds')] as $key => $label)
                    <div>
                        <dt class="text-par-s text-lab-sc">{{ $label }}</dt>
                        <dd class="font-semibold">{{ \App\Support\Num::currency($fixedCampaignTotals[$key] / 100, 'USD') }}</dd>
                    </div>
                @endforeach
            </dl>
        @endif
        <div class="business-wallet-actions mt-4 grid grid-cols-1 gap-3 min-[360px]:grid-cols-2 sm:mt-8 sm:grid-cols-3">
            <a href="{{ url('wallet?action=deposit') }}" class="group min-h-28 rounded-3xl bg-bg-pr p-4 transition-all duration-300 ease-in-out active:bg-fill-tr sm:min-h-32 sm:rounded-2xl">
                <span class="mb-3 inline-flex size-10 items-center justify-center rounded-2xl bg-brand-900 text-white">
                    <x-ui-icon name="plus" type="solid"></x-ui-icon>
                </span>
                <strong class="block text-par-m font-bold leading-5 text-lab-pr2">
                    {{ __('api/wallet.deposit_money') }}
                </strong>
                <span class="mt-1 block text-par-s leading-5 text-lab-sc">
                    {{ __('api/wallet.add_money_to_wallet') }}
                </span>
            </a>

            <a href="{{ url('wallet?action=transfer') }}" class="group min-h-28 rounded-3xl bg-bg-pr p-4 transition-all duration-300 ease-in-out active:bg-fill-tr sm:min-h-32 sm:rounded-2xl">
                <span class="mb-3 inline-flex size-10 items-center justify-center rounded-2xl bg-fill-pr text-brand-900">
                    <x-ui-icon name="arrow-up-right" type="line"></x-ui-icon>
                </span>
                <strong class="block text-par-m font-bold leading-5 text-lab-pr2">
                    {{ __('api/wallet.transfer_money') }}
                </strong>
                <span class="mt-1 block text-par-s leading-5 text-lab-sc">
                    {{ __('api/wallet.send_to_another') }}
                </span>
            </a>

            <a href="{{ route('business.wallet.create-cashout') }}" class="business-wallet-action-wide group min-h-28 rounded-3xl bg-bg-pr p-4 transition-all duration-300 ease-in-out active:bg-fill-tr min-[360px]:col-span-2 sm:min-h-32 sm:col-span-1 sm:rounded-2xl">
                <span class="mb-3 inline-flex size-10 items-center justify-center rounded-2xl bg-fill-pr text-brand-900">
                    <x-ui-icon name="wallet-01" type="solar"></x-ui-icon>
                </span>
                <strong class="block text-par-m font-bold leading-5 text-lab-pr2">
                    {{ __('business/wallet.request_withdrawal') }}
                </strong>
                <span class="mt-1 block text-par-s leading-5 text-lab-sc">
                    {{ __('business/wallet.withdrawal_title') }}
                </span>
            </a>
        </div>
    </div>
    @if($rewardProgress)
        <div wire:key="monthly-reward" class="mt-4 rounded-2xl border border-brand-200 bg-brand-50 p-4 text-lab-pr2">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <p class="text-par-m font-bold">Monthly Reward — ${{ number_format($rewardProgress['reward_amount'], 2) }}</p>
                    <p class="mt-1 text-par-s text-lab-sc">Complete 7 posts each cycle to unlock your campaign reward.</p>
                </div>
                <span class="rounded-full bg-white px-3 py-1 text-par-s font-semibold">
                    {{ ucfirst($rewardProgress['status']) }}
                </span>
            </div>
            <div class="mt-3 grid gap-2 text-par-s sm:grid-cols-2">
                <span>Posts: {{ $rewardProgress['posts_completed'] }}/{{ $rewardProgress['required_posts'] }}</span>
                <span>Account age: {{ $rewardProgress['account_age_days'] }}/{{ $rewardProgress['account_age_required'] }} days</span>
            </div>
            @if($rewardProgress['eligible'] && ! $rewardProgress['claimed'])
                <form method="POST" action="{{ route('business.wallet.reward.claim') }}" class="mt-3">
                    @csrf
                    <button type="submit" class="rounded-xl bg-brand-900 px-4 py-2 text-par-s font-semibold text-white">Claim Reward</button>
                </form>
            @elseif($rewardProgress['claimed'])
                <p class="mt-3 text-par-s font-semibold text-green-700">Reward claimed{{ $rewardProgress['claimed_at'] ? ' on '.\Illuminate\Support\Carbon::parse($rewardProgress['claimed_at'])->format('M j, Y') : '' }}.</p>
            @endif
        </div>
    @endif
    <div class="px-4 py-4">
        <p class="text-center text-par-s leading-6 text-lab-sc">
            {!! __('business/wallet.about_wallet_text', [
                'wallet_name' => config('wallet.name'),
                'about_link' => config('wallet.about_link')
            ]) !!}
        </p>
    </div>
</div>
