<template>
    <section class="space-y-4" aria-labelledby="virtual-cards-title">
        <header class="flex flex-wrap items-center justify-between gap-2">
            <h2 id="virtual-cards-title" class="text-par-l font-medium text-lab-pr">{{ $t('virtual_cards.title') }}</h2>
        </header>
        <p v-if="error" role="alert" class="rounded-xl border border-bord-pr p-3 text-par-s text-lab-pr">{{ error }}</p>
        <p v-if="loading" class="skeleton h-40 rounded-xl" role="status"><span class="sr-only">{{ $t('labels.loading') }}</span></p>
        <WalletButton v-else-if="!settings" :label="$t('wallet.try_again')" @click="load()" />
        <div v-else-if="!selected" class="mx-auto max-w-md space-y-3 bg-bg-pr pb-4 text-center text-lab-pr">
            <VirtualCardFace portrait :preview-name="settings.billing_defaults?.name" />
            <p class="mx-auto w-fit rounded-full bg-fill-qt px-4 py-1.5 text-sm font-medium">{{ $t('virtual_cards.design_free') }}</p>
            <dl class="space-y-2 px-1 pt-2 text-left text-sm text-lab-sc">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <dt>{{ $t('virtual_cards.monthly_limit') }}</dt>
                    <dd class="font-medium tabular-nums text-lab-pr">{{ usd(settings.max_limit_cents) }}</dd>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-x-2">
                    <dt class="flex items-center">{{ balanceLabel(settings.provider_mode) }}<WalletBalanceToggle v-model="visible" /></dt>
                    <dd class="font-medium tabular-nums text-lab-pr">{{ balance(settings.available_cents) }}</dd>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-bord-pr pt-3 text-base font-medium text-lab-pr">
                    <dt>{{ $t('virtual_cards.fee_label') }}</dt>
                    <dd class="text-xl font-semibold tabular-nums">{{ feeLabel(settings.fee_cents) }}</dd>
                </div>
            </dl>
            <p v-if="settings.provider_mode === 'test'" class="text-sm text-lab-sc">{{ $t('virtual_cards.test_fee_note') }}</p>
            <WalletButton class="apply-card w-full" :disabled="!canStart && !needsDeposit" :busy="checkingOffer" :aria-describedby="offerMessage ? 'card-order-status' : undefined"
                :label="$t('virtual_cards.apply', { amount: feeLabel(settings.fee_cents) })" @click="applyForCard" />
            <p v-if="offerMessage" id="card-order-status" role="status" class="text-sm text-lab-sc">{{ offerMessage }}</p>
        </div>
        <div v-else class="cards-layout">
            <nav v-if="cards.length > 1" class="cards-picker min-w-0" :aria-label="$t('virtual_cards.choose')">
                <span id="cards-picker-label" class="block text-par-s text-lab-sc">{{ $t('virtual_cards.choose') }}</span>
                <button type="button" class="card-field card-picker-trigger items-center justify-between gap-3 border border-bord-pr bg-fill-fv text-left text-lab-pr"
                    aria-haspopup="dialog" :aria-expanded="dialog === 'choose'" aria-labelledby="cards-picker-label cards-picker-value" @click="openDialog('choose')">
                    <span id="cards-picker-value" class="min-w-0 flex-1 wrap-anywhere">{{ cardLabel(selected) }}</span>
                    <SvgIcon name="chevron-down" type="line" classes="size-5 shrink-0" aria-hidden="true" />
                </button>
            </nav>
            <div class="dashboard">
                <div class="min-w-0 space-y-4 rounded-2xl border border-bord-pr bg-bg-pr p-4">
                    <VirtualCardFace :card="selected" :portrait="selected.status === 'processing'" :details="revealed"
                        :flipped="cardFlipped" :issuing="selected.id === newCardId && selected.status === 'active'" @copy="copyDetail" />
                    <template v-if="canReapply">
                        <WalletButton class="apply-card w-full" :disabled="!canStart && !needsDeposit" :busy="checkingOffer" :label="$t('virtual_cards.apply', { amount: feeLabel(settings.fee_cents) })" @click="applyForCard" />
                        <p v-if="offerMessage" role="status" class="text-sm text-lab-sc">{{ offerMessage }}</p>
                    </template>
                    <p v-if="revealError" role="alert" class="text-par-s text-lab-pr">{{ revealError }}</p>
                    <p v-if="copiedField" role="status" class="text-center text-par-s text-lab-sc">{{ $t('virtual_cards.copied') }}</p>
                    <div class="grid grid-cols-2 gap-2">
                        <WalletButton :icon="cardFlipped ? 'eye-off' : 'eye'" :label="$t(cardFlipped ? 'virtual_cards.hide_details' : 'virtual_cards.view_details')"
                            :disabled="selected.status !== 'active'" @click="openReveal" />
                        <WalletButton icon="settings-01" :label="$t('virtual_cards.dialog_more')" @click="openDialog('more')" />
                    </div>
                    <div class="space-y-1">
                        <p class="wrap-anywhere text-par-m font-medium text-lab-pr">{{ selected.nickname }}</p>
                        <p class="text-par-s text-lab-sc" role="status">{{ $t('virtual_cards.status_' + selected.status) }} · {{ $t('virtual_cards.purpose_' + selected.purpose) }}<template v-if="selected.provider_mode === 'test'"> · {{ $t('virtual_cards.mode_test') }}</template></p>
                        <p v-if="selected.message" class="text-par-s text-lab-sc">{{ selected.message }}</p>
                    </div>
                    <div class="space-y-2 border-t border-bord-pr pt-4 text-sm">
                        <div class="flex items-center justify-between gap-2">
                            <p class="text-lab-sc">{{ $t('virtual_cards.spendable') }}</p>
                            <WalletBalanceToggle v-model="visible" />
                        </div>
                        <p class="text-2xl font-semibold tabular-nums">{{ balance(selected.status === 'active' ? details.spendable_cents : 0) }}</p>
                        <p class="text-lab-sc">{{ balanceLabel(selected.provider_mode) }} · {{ balance(details.available_cents) }}</p>
                        <template v-if="selected.reserved">
                            <p class="text-lab-sc">{{ $t('virtual_cards.budget') }} · {{ balance(details.budget_cents) }}</p>
                            <p v-if="details.budget_pending" role="status">{{ $t('virtual_cards.move_pending') }}</p>
                            <WalletButton v-else-if="selected.status === 'active' && details.id === selected.id" class="w-full"
                                :label="$t('virtual_cards.dialog_move')" @click="openMove" />
                            <details v-if="details.moves?.length" class="text-sm">
                                <summary class="cursor-pointer py-2">{{ $t('virtual_cards.moves') }}</summary>
                                <div v-for="move in details.moves" :key="move.id" class="flex justify-between gap-2 py-1">
                                    <span>{{ dateLabel(move.created_at) }} · {{ $t('virtual_cards.move_' + (['increase','reduce'].includes(move.phase) ? 'pending' : move.phase)) }}</span>
                                    <span class="shrink-0">{{ move.from_card === selected.id ? '−' : '+' }}{{ balance(move.amount_cents) }}</span>
                                </div>
                            </details>
                        </template>
                        <p>{{ $t('virtual_cards.interval_' + selected.interval) }} · {{ remaining == null ? '—' : usd(used) }} / {{ usd(selected.limit_cents) }}</p>
                        <div v-if="remaining != null" class="flex items-center gap-2">
                            <progress class="h-2 min-w-0 flex-1 accent-indigo-500" :aria-label="$t('virtual_cards.spent_against_limit')" :value="used" :max="selected.limit_cents"></progress>
                            <span>{{ spentPercent }}</span>
                        </div>
                        <p v-if="details.funding_health === 'empty' || details.funding_health === 'unknown'" role="status" class="text-sm text-lab-sc">
                            {{ $t('virtual_cards.funding_' + details.funding_health) }}
                        </p>
                        <p v-if="resetsAt" class="text-lab-sc">{{ $t('virtual_cards.resets', { time: dateLabel(resetsAt) }) }}</p>
                    </div>
                </div>
                <section id="card-activity" class="space-y-2 rounded-xl border border-bord-pr bg-bg-pr p-4" aria-labelledby="card-activity-title">
                    <div v-if="chart.some(month => month.amount)" class="chart mb-4">
                        <p class="text-sm text-lab-sc">{{ $t('virtual_cards.chart') }}</p>
                        <div class="flex h-28 items-end gap-2">
                            <div v-for="month in chart" :key="month.period" class="min-w-0 flex-1 rounded-t bg-fill-qt"
                                :title="month.period + ' · ' + usd(month.amount)" :style="{ height: month.height, backgroundColor: month.amount ? '#7164dc' : undefined }"></div>
                        </div>
                        <div class="flex justify-between text-xs text-lab-sc"><span>{{ chart[0].period }}</span><span>{{ chart[11].period }}</span></div>
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 id="card-activity-title" tabindex="-1" class="text-base font-medium">{{ $t('virtual_cards.activity') }}</h3>
                        <WalletButton secondary :label="$t('virtual_cards.filter')" @click="openDialog('filter')" />
                    </div>
                    <p v-if="activityError" role="alert" class="text-par-s text-lab-sc">{{ activityError }}</p>
                    <p v-else-if="!items.length" class="text-par-s text-lab-sc">{{ activityBusy ? $t('labels.loading') : $t('virtual_cards.no_activity') }}</p>
                    <ul v-else class="divide-y divide-bord-pr">
                        <li v-for="(item, index) in items" :key="item.id" class="py-2 text-sm">
                            <p v-if="day(item) !== day(items[index - 1])" class="py-2 text-xs text-lab-sc">{{ day(item) }}</p>
                            <button type="button" class="flex min-h-11 w-full items-center justify-between gap-2 text-left" @click="receipt = item; openDialog('receipt')">
                                <span class="flex size-9 shrink-0 items-center justify-center overflow-hidden rounded-full border border-bord-pr bg-white text-gray-700">
                                    <img v-if="merchantLogo(item) && !brokenLogos[item.id]" :src="merchantLogo(item)" alt="" referrerpolicy="no-referrer"
                                        loading="lazy" class="size-7 object-contain" @error="brokenLogos[item.id] = true">
                                    <span v-else>{{ item.merchant?.slice(0, 1).toUpperCase() || '•' }}</span>
                                </span>
                                <span class="min-w-0 flex-1 wrap-anywhere">
                                    <span class="block font-medium">{{ item.merchant || $t('virtual_cards.activity') }}</span>
                                    <span class="block text-xs text-lab-sc">{{ localTime(item) }} · •••• {{ selected.last_four }}</span>
                                    <span v-if="item.status === 'DECLINED'" class="block text-xs text-red-600">{{ reasonLabel(item) }}</span>
                                </span>
                                <span class="text-right tabular-nums">{{ amountLabel(item) }}
                                    <span class="block text-xs" :class="item.status === 'DECLINED' ? 'text-red-600' : 'text-lab-sc'">{{ statusLabel(item) }}</span>
                                </span>
                            </button>
                        </li>
                    </ul>
                    <WalletButton v-if="hasMore || activityError" :label="$t(activityError ? 'wallet.try_again' : 'virtual_cards.load_more')"
                        :busy="activityBusy" @click="loadActivity(page + 1)" />
                </section>
            </div>
        </div>
    </section>

    <WalletDialog v-if="dialog" :title="$t(dialog === 'choose' ? 'virtual_cards.choose' : 'virtual_cards.dialog_' + dialog)" icon="credit-card-up"
        :busy="busy" :bottom-sheet="dialog !== 'choose'" @close="closeDialog">
        <p v-if="dialogError" role="alert" class="mb-3 text-par-s text-lab-pr">{{ dialogError }}</p>

        <div v-if="dialog === 'choose'" class="space-y-1" role="group" :aria-label="$t('virtual_cards.choose')">
            <button v-for="card in cards" :key="card.id" type="button" :aria-pressed="card.id === selectedId"
                class="flex min-h-12 w-full items-center gap-3 rounded-lg border px-3 py-3 text-left text-par-m transition-colors focus-visible:outline-2 focus-visible:outline-brand-900"
                :class="card.id === selectedId ? 'border-edge-pr bg-fill-qt' : 'border-transparent hover:bg-fill-fv'" @click="chooseCard(card.id)">
                <SvgIcon name="credit-card-02" type="line" classes="size-5 shrink-0 text-lab-sc" aria-hidden="true" />
                <span class="min-w-0 flex-1 wrap-anywhere">{{ cardLabel(card) }}</span>
                <span class="flex size-4 shrink-0 items-center justify-center rounded-full border border-edge-pr" aria-hidden="true">
                    <SvgIcon v-if="card.id === selectedId" name="check" classes="size-3" />
                </span>
            </button>
        </div>
        <form v-else-if="dialog === 'create'" id="billing-form" ref="billingForm" class="space-y-3 text-sm" @submit.prevent="saveBilling">
            <p v-if="settings.funding === 'linked'" class="text-lab-sc">{{ $t('virtual_cards.business_use') }}</p>
            <label v-if="settings.funding === 'reserved'" class="block">{{ $t('virtual_cards.initial_budget') }}
                <input v-model="form.budget" type="number" inputmode="decimal" min="0.01" step="0.01" :max="quotedLimit / 100" required
                    class="card-field border border-bord-pr bg-fill-fv text-lab-pr">
                <span class="text-lab-sc">{{ $t('virtual_cards.budget_note') }}</span>
            </label>
            <VirtualCardBilling v-model="form.billing" :countries="settings.countries" :errors="fields" :disabled="busy" />
            <div class="flex items-center justify-between gap-2">
                <p>{{ balanceLabel(quotedMode) }} · {{ balance(settings.available_cents) }}</p>
                <WalletBalanceToggle v-model="visible" />
            </div>
            <p v-if="quotedMode === 'test'" class="text-lab-sc">{{ $t('virtual_cards.test_fee_note') }}</p>
            <p class="font-medium">{{ $t('virtual_cards.order_fee', { amount: feeLabel(quotedFee) }) }}</p>
            <p v-if="orderBudget">{{ $t('virtual_cards.budget') }} · {{ balance(orderBudget) }}</p>
            <p v-if="short" role="status">{{ $t(orderBudget ? 'virtual_cards.budget_invalid' : 'virtual_cards.balance_low') }}</p>
            <p v-else class="text-lab-sc">{{ $t(orderBudget ? 'virtual_cards.after_budget' : 'virtual_cards.after_fee', { amount: balance(settings.available_cents - quotedFee - (orderBudget || 0)) }) }}</p>
        </form>
        <form v-else-if="dialog === 'move'" id="move-form" class="space-y-4 text-sm" @submit.prevent="moveBudget">
            <p class="wrap-anywhere">{{ cardLabel(selected) }}</p>
            <p>{{ balanceLabel(selected.provider_mode) }} · {{ balance(details.available_cents) }}</p>
            <p>{{ $t('virtual_cards.budget') }} · {{ balance(details.budget_cents) }}</p>
            <select v-model="move.direction" :aria-label="$t('virtual_cards.dialog_move')" class="card-field border border-bord-pr bg-bg-pr">
                <option value="add">{{ $t('virtual_cards.move_add') }}</option>
                <option value="return">{{ $t('virtual_cards.move_return') }}</option>
                <option v-if="destinations.length" value="transfer">{{ $t('virtual_cards.move_transfer') }}</option>
            </select>
            <select v-if="move.direction === 'transfer'" v-model="move.destination" required :aria-label="$t('virtual_cards.choose')" class="card-field border border-bord-pr bg-bg-pr">
                <option value="" disabled>{{ $t('virtual_cards.choose') }}</option>
                <option v-for="dest in destinations" :key="dest.id" :value="dest.id">{{ cardLabel(dest) }}</option>
            </select>
            <label class="block">{{ $t('virtual_cards.move_amount') }}
                <input v-model="move.amount" type="number" inputmode="decimal" min="0.01" step="0.01" required
                    :max="(move.direction === 'add' ? details.available_cents : details.budget_cents) / 100"
                    class="card-field border border-bord-pr bg-fill-fv text-lab-pr">
            </label>
            <p class="text-lab-sc">{{ $t('virtual_cards.budget_note') }}</p>
            <label class="block">{{ $t('virtual_cards.password') }}
                <input v-model="password" type="password" autocomplete="current-password" required class="card-field border border-bord-pr bg-fill-fv text-lab-pr">
            </label>
        </form>
        <div v-else-if="dialog === 'address'" class="wrap-anywhere">{{ address(details.billing) }}</div>
        <div v-else-if="dialog === 'filter'" class="space-y-4">
            <label class="block">{{ $t('virtual_cards.merchant') }}
                <input v-model.trim="search" type="search" maxlength="80" class="card-field border border-bord-pr bg-fill-fv">
            </label>
            <select v-model="filter" :aria-label="$t('wallet.transaction_status')" class="card-field border border-bord-pr bg-bg-pr">
                <option value="">{{ $t('virtual_cards.mode_all') }}</option>
                <option v-for="state in states" :key="state" :value="state">{{ $t('virtual_cards.tx_' + state) }}</option>
            </select>
        </div>
        <div v-else-if="dialog === 'receipt'" class="space-y-2 wrap-anywhere text-sm">
            <p>{{ receipt.merchant }} · •••• {{ selected.last_four }}</p>
            <p class="text-2xl">{{ amountLabel(receipt) }}</p>
            <p>{{ statusLabel(receipt) }} · {{ receipt.occurred_at ? dateLabel(receipt.occurred_at) : '—' }}</p>
            <p v-if="receipt.status === 'DECLINED'" class="text-red-600">{{ reasonLabel(receipt) }}</p>
            <p v-if="receipt.issue">{{ $t('virtual_cards.review') }}</p>
            <p v-if="receipt.details?.billing_amounts">{{ $t('virtual_cards.billing_amount') }} · {{ issuerAmount(receipt.details.billing_amounts, receipt.status) }}</p>
            <p v-if="receipt.details?.category_code">MCC · {{ receipt.details.category_code }}</p>
            <p v-if="receipt.details?.country">{{ [receipt.details.city, receipt.details.country].filter(Boolean).join(', ') }}</p>
            <p v-if="receipt.status === 'DECLINED' && !receipt.debited_cents && !receipt.pending_cents && !receipt.issue">{{ $t('virtual_cards.no_charge') }}</p>
            <p v-if="receipt.pending_cents">{{ $t('virtual_cards.tx_AUTHORIZED') }} · {{ usd(receipt.pending_cents) }}</p>
            <p v-if="receipt.debited_cents">{{ $t('virtual_cards.ledger_purchase') }} · {{ usd(receipt.debited_cents) }}</p>
            <p v-if="receipt.credited_cents">{{ $t('virtual_cards.ledger_refund') }} · {{ usd(receipt.credited_cents) }}</p>
            <ol v-if="receipt.details?.history?.length" class="divide-y divide-bord-pr">
                <li v-for="(step, index) in receipt.details.history" :key="index" class="py-2 text-xs">
                    {{ $t('virtual_cards.tx_' + step.status) }} · {{ dateLabel(step.at) }}
                    <span v-if="step.credit"> · +{{ usd(step.credit) }}</span>
                    <span v-if="step.debit"> · −{{ usd(step.debit) }}</span>
                    <span v-if="step.pending"> · {{ $t('virtual_cards.tx_AUTHORIZED') }} {{ usd(step.pending) }}</span>
                </li>
            </ol>
            <p>{{ $t('virtual_cards.reference') }} · {{ receipt.id.replace(/^live:/, '') }}</p>
        </div>
        <div v-else-if="dialog === 'controls'" class="space-y-2">
            <p>{{ $t('virtual_cards.interval_MONTHLY') }} · {{ usd(selected.limit_cents) }}</p>
            <p>{{ $t('virtual_cards.remaining') }} · {{ remaining == null ? '—' : usd(remaining) }}</p>
            <p v-if="resetsAt">{{ $t('virtual_cards.resets', { time: dateLabel(resetsAt) }) }}</p>
        </div>
        <form v-else-if="dialog === 'limits'" id="virtual-card-form" class="space-y-3" @submit.prevent="submitForm">
            <fieldset :disabled="busy" class="space-y-3">
                <label class="block">{{ $t('virtual_cards.limit_usd') }}
                    <input v-model="form.limit" type="number" min="0.01" :max="settings.max_limit_cents / 100" step="0.01" required class="card-field border border-bord-pr bg-fill-fv text-lab-pr">
                    <span v-if="fields.limit_cents" class="field-error">{{ fields.limit_cents[0] }}</span>
                </label>
                <label class="block">{{ $t('virtual_cards.limit_interval') }}
                    <select v-model="form.interval" class="card-field border border-bord-pr bg-fill-fv text-lab-pr">
                        <option v-for="interval in intervals" :key="interval" :value="interval">{{ $t('virtual_cards.interval_' + interval) }}</option>
                    </select>
                </label>
            </fieldset>
        </form>

        <div v-else-if="dialog === 'more'" class="divide-y divide-bord-pr">
            <WalletRow v-if="['active', 'inactive'].includes(selected?.status)" actionable icon="lock-03"
                :label="$t(selected.status === 'active' ? 'virtual_cards.freeze' : 'virtual_cards.unfreeze')" @click="selected.status === 'active' ? changeStatus('freeze') : selected.issue ? dialogError = selected.message : openDialog('unfreeze')" />
            <WalletRow actionable icon="credit-card-up" :label="$t('virtual_cards.replace')" :disabled="!canReorder"
                class="disabled:cursor-not-allowed disabled:opacity-50" @click="openDialog('reorder')" />
            <WalletRow v-if="['active', 'inactive', 'blocked', 'lost', 'stolen'].includes(selected?.status)" actionable icon="trash-04"
                :label="$t('virtual_cards.cancel')" class="cancel-card" @click="openDialog('cancel')" />
            <WalletRow actionable icon="info-circle" :label="$t('virtual_cards.dialog_billing')" :disabled="!details.billing"
                class="disabled:cursor-not-allowed disabled:opacity-50" @click="openDialog('address')" />
        </div>

        <div v-else-if="dialog === 'reveal'">
            <iframe v-if="revealUrl" :src="revealUrl" title="Airwallex secure card details" referrerpolicy="no-referrer"
                class="w-full rounded-lg border-0 bg-white" :style="{ height: frameHeight + 'px' }" />
            <p v-else-if="!dialogError" role="status">{{ $t('labels.loading') }}</p>
        </div>

        <form v-else-if="['cancel','unfreeze','reorder'].includes(dialog)" id="manage-form" @submit.prevent="changeStatus(dialog)">
            <p v-if="dialog === 'reorder'" class="mb-4 text-sm">{{ $t('virtual_cards.reorder_confirm', { digits: selected?.last_four ?? '—', fee: usd(settings.fee_cents) }) }}</p>
            <label v-if="dialog === 'reorder'" class="mb-4 flex items-start gap-3 text-sm">
                <input v-model="replacementAcknowledged" type="checkbox" class="mt-1 shrink-0" required>
                <span>{{ $t('virtual_cards.reorder_acknowledge', { digits: selected?.last_four ?? '—' }) }}</span>
            </label>
            <p v-if="dialog === 'cancel'" class="mb-4 text-sm">{{ $t('virtual_cards.cancel_confirm', { digits: selected?.last_four ?? '—' }) }}</p>
            <label class="block">{{ $t('virtual_cards.password') }}
                <input v-model="password" type="password" autocomplete="current-password" required class="card-field border border-bord-pr bg-fill-fv text-lab-pr">
            </label>
        </form>
        <p v-else-if="dialog === 'discard'" class="text-par-m text-lab-pr">{{ $t('virtual_cards.discard_confirm') }}</p>

        <template #footer>
            <template v-if="dialog === 'discard'">
                <WalletButton :label="$t('virtual_cards.keep_editing')" @click="dialog = editingDialog" />
                <WalletButton :label="$t('virtual_cards.discard')" @click="dismiss()" />
            </template>
            <template v-else>
                <WalletButton secondary :label="$t(dialog === 'cancel' ? 'virtual_cards.back' : 'labels.close')" @click="closeDialog()" />
                <WalletButton v-if="dialog === 'move'" type="submit" form="move-form" :label="$t('virtual_cards.dialog_move')" :busy="busy" />
                <WalletButton v-if="dialog === 'limits'" type="submit" form="virtual-card-form" :label="$t('virtual_cards.save')" :busy="busy" />
                <WalletButton v-if="dialog === 'create' && short && quotedMode === 'live'" :label="$t('wallet.deposit_money')" @click="deposit" />
                <WalletButton v-else-if="dialog === 'create'" :disabled="short || !canStart" :label="quotedFee === 0 ? $t('virtual_cards.order_free') : $t('virtual_cards.pay', { amount: usd(quotedFee) })" :busy="busy" type="submit" form="billing-form" />
                <WalletButton v-if="dialog === 'filter'" :label="$t('virtual_cards.filter')" @click="applyFilters" />
                <WalletButton v-if="dialog === 'reorder'" type="submit" form="manage-form" :disabled="!canReorder || !replacementAcknowledged" :label="$t('virtual_cards.reorder')" :busy="busy" />
                <WalletButton v-if="['cancel', 'unfreeze'].includes(dialog)" type="submit" form="manage-form" :label="$t('virtual_cards.' + dialog)" :busy="busy" />
            </template>
        </template>
    </WalletDialog>
</template>

<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import VirtualCardFace from './VirtualCardFace.vue';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
import VirtualCardBilling from './VirtualCardBilling.vue';
import WalletButton from './WalletButton.vue';
import WalletBalanceToggle from './WalletBalanceToggle.vue';
import WalletDialog from './WalletDialog.vue';
import WalletRow from './WalletRow.vue';

const props = defineProps({ walletStore: Object, cardRevision: Number });
const emit = defineEmits(['deposit']);
const route = useRoute();
const router = useRouter();

const settings = ref(null);
const selectedId = ref(null);
const newCardId = ref(null);
const visible = ref(!localStorage.getItem('hide_wallet_balance'));
const loading = ref(true);
const error = ref('');
const dialog = ref('');
const dialogError = ref('');
const fields = ref({});
const billingForm = ref(null);
const form = ref({});
const password = ref('');
const replacementAcknowledged = ref(false);
const busy = ref(false);
const revealUrl = ref('');
const revealed = ref(null);
const cardFlipped = ref(false);
const revealBusy = ref(false);
const revealError = ref('');
const copiedField = ref('');
const frameHeight = ref(290);
const remaining = ref(null);
const resetsAt = ref(null);
const items = ref([]);
const hasMore = ref(false);
const page = ref(0);
const activityBusy = ref(false);
const activityError = ref('');
const storageKey = 'wallet:virtual-card:' + (props.walletStore.walletData?.wallet_number || '');
const draft = ref(null);
const quotedLimit = ref(0);
const details = ref({});
const receipt = ref(null);
const search = ref('');
const filter = ref('');
const filters = ref({});
const states = ['AUTHORIZED', 'CLEARED', 'DECLINED', 'REFUNDED', 'REVERSED', 'EXPIRED', 'VERIFIED'];
const used = computed(() => Math.max(0, selected.value.limit_cents - remaining.value));
const spentPercent = computed(() => {
    const percent = used.value / selected.value.limit_cents * 100;
    return percent > 0 && percent < 0.1 ? '<0.1%' : percent.toFixed(1) + '%';
});
const orderBudget = computed(() => settings.value?.funding === 'reserved' ? Math.round(Number(form.value.budget || 0) * 100) : 0);
const short = computed(() => settings.value.available_cents < quotedFee.value + orderBudget.value);
const move = ref({});
const destinations = computed(() => cards.value.filter(c => c.reserved && c.id !== selectedId.value &&
    c.status === 'active' && c.provider_mode === selected.value?.provider_mode));
const chart = computed(() => {
    const now = new Date();
    const months = details.value.monthly ?? {};
    const max = Math.max(1, ...Object.values(months));
    return Array.from({ length: 12 }, (_, i) => {
        const period = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() - 11 + i, 1)).toISOString().slice(0, 7);
        const amount = Number(months[period] || 0);
        return { period, amount, height: Math.max(2, amount / max * 100) + '%' };
    });
});
const day = item => item?.occurred_at ? dateLabel(item.occurred_at, true) : '';
const address = b => b ? [b.name, b.line1, b.line2, b.city, b.state, b.postcode, b.country].filter(Boolean).join(', ') : '';
const brokenLogos = ref({});
const merchantLogo = item => item.details?.logo || (/^paypal(?:$|[ *])/i.test(item.merchant || '') ? '/assets/payments/paypal.png' : '');
const localTime = item => item.occurred_at ? new Date(item.occurred_at.replace(' ', 'T') + (item.occurred_at.includes('T') ? '' : 'Z'))
    .toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '—';
const reasonLabel = item => {
    const reason = item.details?.failure_reason;
    if (reason === 'CURRENCY_NOT_ALLOWED') return __t('virtual_cards.currency_denied');
    if (reason === 'CARD_INACTIVE') return __t('virtual_cards.card_inactive');
    return reason?.replaceAll('_', ' ') || __t('virtual_cards.tx_DECLINED');
};
const statusLabel = item => {
    if (item.status === 'DECLINED') return __t('virtual_cards.tx_DECLINED');
    if (item.issue) return __t('virtual_cards.review');
    if (item.credited_cents > 0 && item.credited_cents < item.debited_cents) return __t('virtual_cards.partial_refund');
    return __t('virtual_cards.tx_' + (item.credited_cents > 0 ? 'REFUNDED' : item.status));
};
function issuerAmount(totals, status) {
    const key = { DECLINED: 'total_declined', AUTHORIZED: 'total_pending', REVERSED: 'total_reversed', EXPIRED: 'total_expired' }[status];
    const amount = totals[key] ?? totals.total_authorized ?? totals.total_debited ?? totals.total_credited;
    if (amount == null) return '—';
    return new Intl.NumberFormat(undefined, { style: 'currency', currency: totals.currency, currencyDisplay: 'code' }).format(amount);
}
const amountLabel = item => {
    const totals = item.details?.transaction_amounts || item.details?.billing_amounts;
    if (totals && (item.status === 'DECLINED' || !item.currency)) return issuerAmount(totals, item.status);
    if (!item.currency) return '—';
    if (item.credited_cents > 0) return '+' + usd(item.credited_cents);
    return (item.debited_cents > 0 ? '−' : '') + usd(item.debited_cents || item.amount_cents);
};
function applyFilters() {
    filters.value = { search: search.value, status: filter.value };
    dismiss();
    items.value = [];
    page.value = 0;
    loadActivity();
}
const intervals = ['DAILY', 'WEEKLY', 'MONTHLY', 'ALL_TIME'];
const cards = computed(() => settings.value?.cards ?? []);
const selected = computed(() => cards.value.find(card => card.id === selectedId.value));
const isOpenCard = card => card.provider_mode === settings.value.provider_mode && !['closed', 'expired', 'failed'].includes(card.status);
const canReapply = computed(() => settings.value?.used_slots === 0 && !cards.value.some(isOpenCard));
const quotedFee = ref(0);
const quotedMode = ref(null);
const orderingMessage = computed(() => {
    if (!settings.value) return '';
    if (settings.value.order_blocker) return settings.value.order_message || __t('virtual_cards.' + settings.value.order_blocker);
    if (!settings.value.ordering) return __t('virtual_cards.ordering_closed');
    if (!settings.value.eligible_wallet) return __t('virtual_cards.wallet_ineligible');
    if (cards.value.some(card => card.status === 'processing' && card.provider_mode === settings.value.provider_mode)) return __t('virtual_cards.order_processing');
    if (settings.value.used_slots >= settings.value.max_cards) return __t('virtual_cards.quota');
    if (!settings.value.eligible_member) return __t('virtual_cards.ineligible');
    if (settings.value.available_cents < settings.value.fee_cents) return __t('virtual_cards.balance_low');
    return '';
});
const canReorder = computed(() => selected.value?.replace_available && settings.value.eligible_member
    && settings.value.eligible_wallet && settings.value.ordering && !settings.value.draft
    && settings.value.available_cents + (details.value.budget_cents ?? 0) >= settings.value.fee_cents
    && details.value.id === selectedId.value && details.value.billing && !details.value.budget_pending
    && !cards.value.some(card => card.provider_mode === selected.value.provider_mode && card.status === 'processing'));
const canStart = computed(() => settings.value && !orderingMessage.value);
const checkingOffer = ref(false);
const needsDeposit = computed(() => settings.value?.provider_mode === 'live' && settings.value.order_blocker === 'balance_low');
const offerMessage = computed(() => {
    if (!needsDeposit.value) return orderingMessage.value;
    if (!visible.value) return __t('virtual_cards.deposit_for_card');
    return __t('virtual_cards.deposit_shortfall', { amount: usd(settings.value.fee_cents - settings.value.available_cents) });
});
let initialForm;
let editingDialog;
let detailVersion = 0;
let pollTimer;
let activityTimer;
let revealTimer;
let copiedTimer;
let revealVersion = 0;
let warmDetails = null;
let warmCardId = null;
let warmUntil = 0;
let warmRequest = null;
let warmExpiryTimer;
let warmVersion = 0;
let warmRetryAt = 0;
let warmTimer;
let warmSuppressed = false;
let version = 0;
let loadInFlight = null;
let disposed = false;

const api = () => colibriAPI().wallet();
const usd = cents => new Intl.NumberFormat(undefined, { style: 'currency', currency: 'USD', currencyDisplay: 'narrowSymbol' }).format(cents / 100);
const balance = cents => !visible.value ? '••••' : cents == null ? '—' : usd(cents);
const feeLabel = cents => cents === 0 ? __t('virtual_cards.free') : usd(cents);
const balanceLabel = mode => __t(mode === 'test' ? 'virtual_cards.test_balance' : 'virtual_cards.wallet_available');
const dateLabel = (date, onlyDay = false) => {
    const value = new Date(date.replace(' ', 'T') + (date.includes('T') ? '' : 'Z'));
    return onlyDay ? value.toLocaleDateString() : value.toLocaleString();
};
const cardLabel = card => card.nickname + (card.last_four ? ' · •••• ' + card.last_four : '')
    + (card.provider_mode === 'test' ? ' · ' + __t('virtual_cards.mode_test') : '');
const message = err => err.response?.data?.errors?.current_password?.[0] || err.response?.data?.message || __t('virtual_cards.provider_unavailable');

function load(silent = false) {
    if (disposed) return;
    return loadInFlight ??= fetchCards(silent).finally(() => { loadInFlight = null; });
}

async function fetchCards(silent) {
    if (!silent) error.value = '';
    try {
        const previous = selected.value?.status;
        const { data } = await api().getFrom('virtual-cards');
        if (disposed) return;
        settings.value = data.data;
        if (!silent && settings.value.draft && canStart.value) openCreate();
        if (dialog.value === 'create' && !canStart.value) dialogError.value = orderingMessage.value;
        if (!selected.value) {
            const saved = localStorage.getItem(storageKey);
            const current = cards.value.find(isOpenCard);
            selectCard(current?.id ?? cards.value.find(card => card.id === saved)?.id ?? cards.value[0]?.id ?? null);
        } else if (previous === 'processing' && selected.value.status !== 'processing') {
            refreshDetails(selectedId.value);
            refreshWallet();
        }
        return true;
    } catch (err) {
        if (!silent) error.value = message(err);
    } finally {
        loading.value = false;
    }
}

async function refreshDetails(id) {
    const current = ++detailVersion;
    if (details.value.id !== id) {
        details.value = {};
        remaining.value = null;
        resetsAt.value = null;
    }
    if (!id) return;
    try {
        const { data } = await api().getFrom('virtual-cards/' + id);
        if (id === selectedId.value && current === detailVersion) {
            if (selected.value && data.data.status !== selected.value.status) {
                if (dialog.value === 'reveal') dismiss();
                load(true);
            }
            details.value = data.data;
            remaining.value = data.data.remaining_cents ?? null;
            resetsAt.value = data.data.resets_at ?? null;
        }
    } catch {
        if (current === detailVersion) {
            remaining.value = null;
            details.value = {};
        }
    }
}

function selectCard(id) {
    selectedId.value = id;
    if (id) localStorage.setItem(storageKey, id);
}

async function loadActivity(next = 1) {
    const id = selectedId.value;
    const query = filters.value;
    if (!id || activityBusy.value) return;
    activityBusy.value = true;
    activityError.value = '';
    try {
        const { data } = await api().params({ page: next, ...filters.value }).getFrom('virtual-cards/' + id + '/activity');
        if (id !== selectedId.value || query !== filters.value) return;
        items.value = next === 1 ? data.data.items : [...items.value, ...data.data.items];
        hasMore.value = data.data.has_more;
        page.value = next;
    } catch (err) {
        if (id === selectedId.value) activityError.value = message(err);
    } finally {
        activityBusy.value = false;
        if (id !== selectedId.value || query !== filters.value) loadActivity();
    }
}

function refreshWallet() {
    return Promise.allSettled([props.walletStore.fetchWalletData({ silent: true }), props.walletStore.fetchTransactions()]);
}

function openDialog(name) {
    if (name !== 'reveal') clearCardDetails();
    replacementAcknowledged.value = false;
    dialogError.value = '';
    fields.value = {};
    dialog.value = name;
    if (!route.query.card_dialog) router.push({ query: { ...route.query, card_dialog: '1' } });
}

async function chooseCard(id) {
    resetDialog();
    const { card_dialog, ...query } = route.query;
    if (card_dialog) await router.replace({ query });
    selectCard(id);
    nextTick(prefetchCardDetails);
}

function openReveal() {
    if (cardFlipped.value) {
        clearCardDetails();
        warmSuppressed = true;
        return;
    }
    revealError.value = '';
    if (selected.value?.company) cardFlipped.value = true;
    else openDialog('reveal');
    reveal();
}

function clearCardDetails() {
    revealVersion++;
    clearTimeout(revealTimer);
    clearTimeout(copiedTimer);
    clearWarmDetails();
    revealed.value = null;
    cardFlipped.value = false;
    revealBusy.value = false;
    copiedField.value = '';
}

function clearWarmDetails() {
    warmVersion++;
    clearTimeout(warmExpiryTimer);
    warmDetails = null;
    warmCardId = null;
    warmUntil = 0;
    warmRequest = null;
}

function validDirectDetails(data) {
    return data?.kind === 'direct' && /^\d{12,19}$/.test(data.number)
        && /^\d{3,4}$/.test(data.cvv) && Number.isInteger(Number(data.expiry_month))
        && Number(data.expiry_month) >= 1 && Number(data.expiry_month) <= 12
        && Number.isInteger(Number(data.expiry_year));
}

function takeWarmDetails(id) {
    if (warmCardId !== id || !warmDetails || Date.now() >= warmUntil) return null;
    const cached = warmDetails;
    clearWarmDetails();
    return cached;
}

function prefetchCardDetails() {
    const card = selected.value;
    if (disposed || document.hidden || warmSuppressed || card?.status !== 'active' || !card.company
        || cardFlipped.value || dialog.value || Date.now() < warmRetryAt) return;
    if (warmCardId === card.id && warmDetails && Date.now() < warmUntil - 5000) return;
    if (warmCardId === card.id && warmRequest) return warmRequest;
    if (warmCardId !== card.id || !warmDetails || Date.now() >= warmUntil) clearWarmDetails();
    else {
        warmVersion++;
        clearTimeout(warmExpiryTimer);
        warmExpiryTimer = setTimeout(() => {
            if (Date.now() >= warmUntil) clearWarmDetails();
        }, Math.max(0, warmUntil - Date.now()));
    }
    const generation = warmVersion;
    warmCardId = card.id;
    warmRetryAt = Date.now() + 20000;
    warmRequest = (async () => {
        try {
            const { data } = await api().with({ prefetch: true }).sendTo('virtual-cards/' + card.id + '/reveal');
            if (generation !== warmVersion || selectedId.value !== card.id || document.hidden || disposed) return;
            if (!validDirectDetails(data.data)) {
                warmSuppressed = true;
                return;
            }
            const providerExpiry = Date.parse(data.data.expires_at);
            const remaining = providerExpiry - Date.now();
            if (!Number.isFinite(remaining) || remaining <= 0) return;
            warmDetails = { details: { number: data.data.number, cvv: data.data.cvv,
                expiry_month: data.data.expiry_month, expiry_year: data.data.expiry_year },
                expiresAt: providerExpiry };
            clearTimeout(warmExpiryTimer);
            warmUntil = Date.now() + Math.min(30000, remaining);
            warmExpiryTimer = setTimeout(() => {
                if (generation === warmVersion) clearWarmDetails();
            }, Math.min(30000, remaining));
        } catch {
            warmSuppressed = true;
            // The ordinary reveal path reports errors after the user requests details.
        } finally {
            if (generation === warmVersion) warmRequest = null;
        }
    })();
    return warmRequest;
}

async function copyDetail(field) {
    if (!revealed.value) return;
    const generation = revealVersion;
    const value = field === 'number' ? revealed.value.number : field === 'cvv' ? revealed.value.cvv
        : field === 'expiry' ? String(revealed.value.expiry_month).padStart(2, '0') + ' / ' + revealed.value.expiry_year : '';
    if (!value) return;
    try {
        await navigator.clipboard.writeText(value);
        if (generation !== revealVersion) return;
        copiedField.value = field;
        clearTimeout(copiedTimer);
        copiedTimer = setTimeout(() => { copiedField.value = ''; }, 1800);
    } catch {
        revealError.value = __t('virtual_cards.copy_failed');
    }
}

async function applyForCard() {
    if (checkingOffer.value) return;
    checkingOffer.value = true;
    error.value = '';
    try {
        if (!await load(true)) {
            if (!disposed) error.value = __t('virtual_cards.provider_unavailable');
            return;
        }
        if (disposed || dialog.value) return;
        if (needsDeposit.value) emit('deposit', offerMessage.value);
        else if (canStart.value) openCreate();
    } finally {
        checkingOffer.value = false;
    }
}

function openCreate() {
    draft.value = settings.value.draft ?? null;
    quotedFee.value = draft.value?.fee_cents ?? settings.value.fee_cents;
    quotedLimit.value = draft.value?.limit_cents ?? settings.value.max_limit_cents;
    quotedMode.value = draft.value?.provider_mode ?? settings.value.provider_mode;
    const defaults = settings.value.billing_defaults ?? {};
    form.value = { billing: { country: '', ...defaults, ...draft.value?.billing, name: defaults.name } };
    if (settings.value.funding === 'reserved') form.value.budget = draft.value ? draft.value.budget_cents / 100 : '';
    initialForm = JSON.stringify(form.value);
    openDialog('create');
}

async function saveBilling() {
    if (busy.value || short.value || !canStart.value) return;
    if (draft.value && JSON.stringify(form.value) === initialForm) return submitForm();
    const generation = version;
    busy.value = true;
    dialogError.value = '';
    fields.value = {};
    try {
        const { budget } = form.value;
        const payload = { billing: { ...form.value.billing } };
        if (settings.value.funding === 'reserved') payload.budget_cents = Math.round(Number(budget) * 100);
        const { data } = await api().with(payload).sendTo('virtual-cards/draft');
        if (version !== generation) return;
        const review = data.data;
        settings.value.draft = review;
        if (review.fee_cents !== quotedFee.value || review.provider_mode !== quotedMode.value
            || JSON.stringify(payload.billing) !== JSON.stringify(form.value.billing)
            || review.billing.name !== form.value.billing.name || (review.budget_cents ?? 0) !== orderBudget.value) {
            await load(true);
            if (version !== generation) return;
            openCreate();
            dialogError.value = __t('virtual_cards.expired_review');
            return;
        }
        draft.value = review;
        initialForm = JSON.stringify(form.value);
        busy.value = false;
        await submitForm();
    } catch (err) {
        if (version !== generation) return;
        fields.value = err.response?.data?.errors ?? {};
        busy.value = false;
        await nextTick();
        if (version !== generation) return;
        const invalid = billingForm.value?.querySelector('[aria-invalid="true"]');
        if (invalid) {
            invalid.focus({ preventScroll: true });
            invalid.scrollIntoView({ block: 'center' });
        } else {
            dialogError.value = Object.values(fields.value).flat()[0] || message(err);
        }
    } finally {
        if (version === generation) busy.value = false;
    }
}

function deposit() {
    dismiss();
    emit('deposit');
}

watch(() => props.walletStore.walletData?.balance?.formatted, async () => {
    await load(true);
    if (selectedId.value) refreshDetails(selectedId.value);
    if (!dialog.value && draft.value && settings.value.draft && !short.value && canStart.value) openCreate();
});
function openLimits() {
    form.value = { limit: selected.value.limit_cents / 100, interval: selected.value.interval };
    initialForm = JSON.stringify(form.value);
    openDialog('limits');
}

function dirty() {
    return !busy.value && ['create', 'limits'].includes(dialog.value) && JSON.stringify(form.value) !== initialForm;
}

function closeDialog() {
    if (busy.value) return;
    if (dirty()) {
        editingDialog = dialog.value;
        dialog.value = 'discard';
    } else {
        dismiss();
    }
}

function resetDialog() {
    version++;
    clearTimeout(revealTimer);
    revealUrl.value = '';
    clearCardDetails();
    password.value = '';
    replacementAcknowledged.value = false;
    dialog.value = '';
    busy.value = false;
}

function dismiss() {
    resetDialog();
    const { card_dialog, ...query } = route.query;
    if (card_dialog) router.replace({ query });
}

function allowNavigation() {
    if (dirty() && !window.confirm(__t('virtual_cards.discard_confirm'))) return false;
    resetDialog();
    return true;
}

onBeforeRouteUpdate(to => {
    if (!to.query.card_dialog && dialog.value) return allowNavigation();
});
onBeforeRouteLeave(allowNavigation);

function hideSensitive() {
    if (cardFlipped.value || revealBusy.value) clearCardDetails();
    else clearWarmDetails();
    if (['reveal', 'address', 'cancel', 'reorder', 'unfreeze', 'move'].includes(dialog.value)) dismiss();
}

function visibilityChange() {
    if (document.hidden) hideSensitive();
    else {
        warmSuppressed = false;
        warmRetryAt = 0;
        prefetchCardDetails();
        load(true);
        if (page.value <= 1) loadActivity();
    }
}

function frameMessage(event) {
    const frame = document.querySelector('iframe[title="Airwallex secure card details"]');
    if (!revealUrl.value || event.origin !== 'https://airwallex.com' || event.source !== frame?.contentWindow) return;
    if (event.data?.type?.endsWith(':details:resize')) frameHeight.value = Math.max(180, Math.min(560, Number(event.data.height) || 290));
    if (event.data?.type?.endsWith(':details:error')) {
        revealUrl.value = '';
        dialogError.value = __t('virtual_cards.reveal_unavailable');
    }
}

async function submitForm() {
    if (busy.value) return;
    const mode = dialog.value;
    const generation = version;
    const payload = mode === 'create' ? { request_id: draft.value.request_id }
        : { limit_cents: Math.round(Number(form.value.limit) * 100), interval: form.value.interval };

    busy.value = true;
    fields.value = {};
    dialogError.value = '';
    try {
        const path = mode === 'create' ? 'virtual-cards' : 'virtual-cards/' + selectedId.value + '/limits';
        const { data } = await api().with(payload).sendTo(path);
        if (disposed) return;
        settings.value.draft = null;
        draft.value = null;
        if (mode === 'create') newCardId.value = data.data.id;
        settings.value.cards = [data.data, ...cards.value.filter(card => card.id !== data.data.id)];
        if (selectedId.value === data.data.id) refreshDetails(data.data.id);
        selectCard(data.data.id);
        if (version === generation) dismiss();
        load(true);
        refreshWallet();
    } catch (err) {
        if (version !== generation) return;
        fields.value = err.response?.data?.errors ?? {};
        dialogError.value = Object.values(fields.value).flat()[0] || message(err);
        if (mode === 'create') {
            if (fields.value.request_id) draft.value = null;
            await load(true);
            if (version === generation && settings.value.billing_defaults) {
                form.value.billing.name = settings.value.billing_defaults.name;
            }
        }
    } finally {
        if (version === generation) busy.value = false;
    }
}

function openMove() {
    move.value = { id: selectedId.value, direction: 'add', destination: '', amount: '', request_id: crypto.randomUUID() };
    openDialog('move');
}

async function moveBudget() {
    if (busy.value || move.value.id !== selectedId.value || details.value.budget_pending) return;
    const { id, direction, amount, destination, request_id } = move.value;
    const generation = version;
    busy.value = true;
    dialogError.value = '';
    try {
        const payload = { direction, amount_cents: Math.round(Number(amount) * 100), current_password: password.value, request_id };
        if (direction === 'transfer') payload.destination = destination;
        const { data } = await api().with(payload).sendTo('virtual-cards/' + id + '/move');
        if (generation === version) {
            dismiss();
            error.value = ['failed', 'returned'].includes(data.data.phase) ? __t('virtual_cards.move_' + data.data.phase) : '';
        }
    } catch (err) {
        if (generation === version) dialogError.value = Object.values(err.response?.data?.errors ?? {}).flat()[0] || message(err);
    } finally {
        if (generation === version) busy.value = false;
        password.value = '';
        await Promise.allSettled([refreshDetails(id), load(true), refreshWallet()]);
    }
}

async function changeStatus(action) {
    if (busy.value) return;
    const generation = version;
    busy.value = true;
    dialogError.value = '';
    try {
        const reorder = action === 'reorder';
        if (reorder && (!canReorder.value || !replacementAcknowledged.value)) return;
        const oldCard = selected.value;
        const billing = { ...details.value.billing };
        const payload = { action, confirm: action === 'cancel' || reorder, current_password: password.value };
        if (reorder) {
            payload.quoted_fee = settings.value.fee_cents;
            payload.replacement_acknowledged = true;
        }
        const { data } = await api().with(payload).sendTo('virtual-cards/' + oldCard.id + '/status');
        if (disposed) return;
        settings.value.cards = cards.value.map(card => card.id === data.data.id ? data.data : card);
        if (selectedId.value === oldCard.id) refreshDetails(oldCard.id);
        if (!reorder) {
            if (version === generation) dismiss();
            if (data.data.status === 'closed') {
                load(true);
                refreshWallet();
            }
            return;
        }
        await Promise.allSettled([load(true), refreshWallet()]);
        if (version !== generation) return;
        password.value = '';
        if (data.data.status === 'closed' && canStart.value && !settings.value.draft
            && settings.value.provider_mode === oldCard.provider_mode) {
            openCreate();
            form.value.billing = { ...billing, name: settings.value.billing_defaults.name };
        } else {
            dismiss();
            error.value = orderingMessage.value || __t('virtual_cards.action_unavailable');
        }
    } catch (err) {
        if (version === generation) {
            password.value = '';
            dialogError.value = message(err);
            load(true);
        }
    } finally {
        if (version === generation) busy.value = false;
    }
}

async function reveal() {
    if (busy.value || revealBusy.value) return;
    const generation = version;
    const direct = !!selected.value?.company;
    const directGeneration = ++revealVersion;
    if (direct) revealBusy.value = true;
    else busy.value = true;
    dialogError.value = '';
    try {
        if (direct) {
            let cached = takeWarmDetails(selectedId.value);
            const pending = !cached && warmCardId === selectedId.value ? warmRequest : null;
            if (pending) await pending;
            if (version !== generation || directGeneration !== revealVersion || document.hidden) return;
            if (!cached) cached = takeWarmDetails(selectedId.value);
            if (cached) {
                revealed.value = cached.details;
                revealTimer = setTimeout(() => { clearCardDetails(); warmSuppressed = true; }, Math.min(60000, Math.max(0, cached.expiresAt - Date.now())));
                return;
            }
        }
        const { data } = await api().with({}).sendTo('virtual-cards/' + selectedId.value + '/reveal');
        if (version !== generation || directGeneration !== revealVersion || document.hidden) return;
        if (data.data.kind === 'direct') {
            if (!direct || !validDirectDetails(data.data)) throw new Error();
            revealed.value = { number: data.data.number, cvv: data.data.cvv,
                expiry_month: data.data.expiry_month, expiry_year: data.data.expiry_year };
            const expiry = Date.parse(data.data.expires_at);
            revealTimer = setTimeout(() => { clearCardDetails(); warmSuppressed = true; }, Math.max(0, Math.min(60000, (expiry || Date.now() + 60000) - Date.now())));
            return;
        }
        const url = new URL(data.data.url);
        if (url.origin !== 'https://airwallex.com' || !url.pathname.startsWith('/issuing/pci/v2/')) throw new Error();
        if (direct) {
            cardFlipped.value = false;
            openDialog('reveal');
        }
        revealUrl.value = url.href;
        const expiry = Date.parse(data.data.expires_at);
        revealTimer = setTimeout(hideSensitive, Math.max(0, Math.min(60000, (expiry || Date.now() + 60000) - Date.now())));
    } catch (err) {
        if (version !== generation || directGeneration !== revealVersion) return;
        const text = err.response?.data?.message || __t('virtual_cards.reveal_unavailable');
        if (direct) {
            cardFlipped.value = false;
            revealError.value = text;
        }
        else dialogError.value = text;
    } finally {
        if (version === generation && directGeneration === revealVersion) {
            if (direct) revealBusy.value = false;
            else busy.value = false;
        }
    }
}

watch(() => props.cardRevision, async () => {
    if (disposed || document.hidden) return;
    await load(true);
    if (disposed) return;
    if (selected.value?.status !== 'active' && dialog.value === 'reveal') dismiss();
    refreshDetails(selectedId.value);
    if (page.value <= 1) loadActivity();
});

watch(selected, card => {
    if (card?.status !== 'active') clearCardDetails();
    if (!card || card.id !== newCardId.value || !['processing', 'active'].includes(card.status)) newCardId.value = null;
});

watch(() => selected.value?.status, (status, previous) => {
    if (status === 'active' && previous && previous !== 'active') {
        warmSuppressed = false;
        warmRetryAt = 0;
        prefetchCardDetails();
    }
});

watch(selectedId, id => {
    clearCardDetails();
    warmSuppressed = false;
    warmRetryAt = 0;
    revealError.value = '';
    items.value = [];
    page.value = 0;
    hasMore.value = false;
    refreshDetails(id);
    loadActivity();
    prefetchCardDetails();
});

onMounted(() => {
    if (route.query.card_dialog) dismiss();
    load();
    pollTimer = setInterval(() => {
        if (!document.hidden && details.value.budget_pending) {
            refreshDetails(selectedId.value).then(() => { if (!details.value.budget_pending) refreshWallet(); });
        }
        if (!document.hidden && cards.value.some(card => ['processing', 'freezing'].includes(card.status))) load(true);
    }, 3500);
    activityTimer = setInterval(() => {
        if (!document.hidden && page.value <= 1 && !dialog.value) {
            if (!settings.value?.ordering || canReapply.value || (!selected.value && !canStart.value)) load(true);
            loadActivity();
            refreshDetails(selectedId.value);
            props.walletStore.fetchWalletData().catch(() => {});
        }
    }, 20000);
    warmTimer = setInterval(prefetchCardDetails, 25000);
    document.addEventListener('visibilitychange', visibilityChange);
    window.addEventListener('pagehide', hideSensitive);
    window.addEventListener('message', frameMessage);
});
onUnmounted(() => {
    disposed = true;
    clearCardDetails();
    resetDialog();
    clearInterval(pollTimer);
    clearInterval(activityTimer);
    clearInterval(warmTimer);
    document.removeEventListener('visibilitychange', visibilityChange);
    window.removeEventListener('pagehide', hideSensitive);
    window.removeEventListener('message', frameMessage);
});
</script>

<style scoped>
section[aria-labelledby="virtual-cards-title"] { container-type: inline-size; }
.apply-card { min-height: 3.25rem; border-radius: 999px; font-size: 1rem; font-weight: 600; }
.apply-card:enabled { background: var(--color-lab-pr); color: var(--color-bg-pr); }
.apply-card:disabled { opacity: 1; color: var(--color-lab-sc); }
.cards-layout, .dashboard { display: grid; gap: 1rem; grid-template-columns: minmax(0, 1fr); align-items: start; }
.chart { display: none; }
@container (min-width: 40rem) {
    .dashboard { grid-template-columns: minmax(0, 1fr) minmax(0, 1.1fr); }
    .chart { display: block; }
}
progress { appearance: none; border: 0; border-radius: 8px; overflow: hidden; background: #8b8ba52b; }
progress::-webkit-progress-bar { background: transparent; }
progress::-webkit-progress-value { background: #7066e5; border-radius: 8px; }
.card-field { display: block; width: 100%; min-height: 44px; margin-top: 0.25rem; border-radius: 0.5rem; padding: 0.45rem 0.6rem; }
.card-picker-trigger { display: flex; }
.field-error { display: block; margin-top: 0.25rem; font-size: 0.875rem; }
.cancel-card :deep(.text-lab-pr) { color: light-dark(#ad252d, #ffa4a4); }
</style>
