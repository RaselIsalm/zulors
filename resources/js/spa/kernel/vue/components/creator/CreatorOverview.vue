<template>
    <div class="min-w-0 space-y-6 font-sans text-lab-pr sm:space-y-7">
        <div v-if="loading" role="status" :aria-label="$t('creator.loading')" class="space-y-4">
            <div class="h-28 rounded-2xl border border-bord-pr bg-fill-fv"></div>
            <div class="h-14 rounded-2xl border border-bord-pr bg-fill-fv"></div>
            <div class="h-11 rounded-xl border border-bord-pr bg-fill-fv"></div>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                <div v-for="item in 6" :key="`creator-skeleton-${item}`" class="h-24 rounded-2xl border border-bord-pr bg-fill-fv"></div>
            </div>
        </div>
        <div v-else-if="statusError && !statusLoaded" class="rounded-2xl border border-bord-pr bg-bg-pr p-5 text-par-m leading-relaxed text-lab-sc sm:p-6" role="status">
            <p>{{ statusError || error }}</p>
            <WalletButton v-if="statusError" class="mt-4" :label="$t('labels.retry')" secondary @click="retryStatus" />
        </div>
        <template v-else>
            <div v-if="statusError || error || dashboardError" class="flex flex-wrap items-center gap-2 rounded-xl border border-bord-pr bg-fill-fv px-3 py-2 text-par-s leading-relaxed text-lab-sc" role="status">
                <span class="min-w-0 flex-1">{{ statusError || error || dashboardError }}</span>
                <WalletButton v-if="statusError" :label="$t('labels.retry')" secondary @click="retryStatus" />
                <WalletButton v-else-if="dashboardError" :label="$t('labels.retry')" secondary @click="load(days)" />
            </div>
            <section class="rounded-2xl border border-bord-pr bg-bg-pr p-4 sm:p-5">
                <div class="flex items-start gap-3">
                    <span class="flex size-10 shrink-0 items-center justify-center rounded-xl border border-bord-pr bg-fill-fv text-lab-pr2" aria-hidden="true">
                        <SvgIcon name="users-01" type="line" classes="size-5" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <h2 class="text-title-3 font-medium leading-snug">{{ $t('creator.monetization') }}</h2>
                        <p class="mt-1 text-par-s leading-relaxed text-lab-sc">{{ eligibility.followers }} / {{ eligibility.minimum_followers }} {{ $t('creator.followers').toLowerCase() }}</p>
                    </div>
                </div>
                <div class="mt-4 h-2 overflow-hidden rounded-full bg-fill-qt" role="progressbar" :aria-label="$t('creator.monetization')" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="progressPercent">
                    <div class="h-full rounded-full bg-brand-900" :style="{ width: `${progress}%` }"></div>
                </div>
                <p class="mt-2 text-par-s leading-relaxed text-lab-sc">{{ $t('creator.follower_progress', { percent: progressPercent }) }}</p>
                <p v-if="remainingFollowers > 0" class="mt-3 text-par-m leading-relaxed text-lab-pr2">{{ $t('creator.followers_remaining', { count: remainingFollowers }) }}</p>
                <p v-else class="mt-3 text-par-m leading-relaxed text-lab-pr2">{{ $t('creator.follower_target_reached') }}</p>
                <p v-if="eligibility.application?.status === 'pending'" class="mt-3 rounded-xl bg-fill-fv px-3 py-2.5 text-par-s leading-relaxed text-lab-pr2">{{ $t('creator.pending_review') }}</p>
                <p v-else-if="eligibility.application?.status === 'rejected'" class="mt-3 rounded-xl bg-fill-fv px-3 py-2.5 text-par-s leading-relaxed text-lab-pr2">{{ eligibility.application.reason || $t('creator.rejected') }}</p>
                <p v-else-if="eligibility.application?.status === 'suspended'" class="mt-3 rounded-xl bg-fill-fv px-3 py-2.5 text-par-s leading-relaxed text-lab-pr2">{{ $t('creator.suspended') }}</p>
                <p v-else-if="!eligibility.enabled" class="mt-3 rounded-xl bg-fill-fv px-3 py-2.5 text-par-s leading-relaxed text-lab-sc">{{ $t('creator.program_closed') }}</p>
                <p v-else-if="!approved && !eligibility.can_apply" class="mt-3 rounded-xl bg-fill-fv px-3 py-2.5 text-par-s leading-relaxed text-lab-sc">{{ $t('creator.reach_requirement') }}</p>
                <WalletButton v-if="eligibility.can_apply" class="mt-5" :label="applying ? $t('creator.submitting') : $t('creator.apply')" icon="arrow-up-right" :busy="applying" @click="apply" />
            </section>
            <template v-if="approved">
            <div v-if="!eligibility.earning_eligible" class="flex flex-wrap items-start gap-3 rounded-2xl border border-bord-pr bg-bg-pr p-3 sm:flex-nowrap sm:p-4" role="status">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-fill-fv text-lab-sc" aria-hidden="true"><SvgIcon name="alert-triangle" type="line" classes="size-5" /></span>
                <p class="min-w-0 flex-1 self-center text-par-s leading-relaxed text-lab-pr2">{{ earningGateMessage }}</p>
                <WalletButton v-if="tab !== 'monetize'" class="shrink-0" :label="$t('creator.payout_setup')" secondary @click="tab = 'monetize'" />
            </div>
            <nav class="flex gap-2 overflow-x-auto pb-1" aria-label="Creator dashboard sections">
                <button v-for="item in tabs" :key="item.key" type="button" class="min-h-11 shrink-0 rounded-xl border px-4 text-par-s font-medium transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-900" :class="tab === item.key ? 'border-brand-900/20 bg-brand-900/5 text-brand-900' : 'border-bord-pr bg-bg-pr text-lab-pr2 hover:bg-fill-fv'" :aria-pressed="tab === item.key" @click="tab = item.key">{{ $t(item.label) }}</button>
            </nav>

            <section v-if="tab === 'home' || tab === 'analytics'" class="space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-title-3 font-medium leading-snug">{{ tab === 'home' ? $t('creator.overview') : $t('creator.analytics') }}</h2>
                    <div class="flex gap-1 rounded-xl border border-bord-pr bg-fill-fv p-1">
                        <button v-for="range in [30, 14, 7]" :key="range" type="button" class="min-h-11 whitespace-nowrap rounded-lg px-3 py-2 text-par-s transition-colors focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-brand-900" :class="days === range ? 'bg-bg-pr font-medium text-lab-pr' : 'text-lab-sc hover:text-lab-pr2'" :aria-pressed="days === range" @click="load(range)">{{ range }} {{ $t('creator.days') }}</button>
                    </div>
                </div>
                <div v-if="!dashboardLoaded && !dashboardError" class="grid grid-cols-2 gap-3 lg:grid-cols-3" role="status" :aria-label="$t('creator.loading')">
                    <div v-for="item in 6" :key="`metric-skeleton-${item}`" class="h-24 rounded-2xl border border-bord-pr bg-fill-fv"></div>
                </div>
                <p v-else-if="dashboardError && !dashboardLoaded" class="rounded-xl border border-bord-pr bg-fill-fv px-3 py-2 text-par-s leading-relaxed text-lab-sc" role="alert">{{ dashboardError }}</p>
                <div v-else class="grid grid-cols-2 gap-3 lg:grid-cols-3">
                    <MetricCard :label="$t('creator.views')" :value="summary.views" icon="eye" />
                    <MetricCard :label="$t('creator.viewers')" :value="summary.viewers" icon="users-01" />
                    <MetricCard :label="$t('creator.engagement_summary')" :value="summary.engagement" icon="heart-rounded" />
                    <MetricCard :label="$t('creator.followers')" :value="summary.total_followers ?? summary.followers" icon="user-01" />
                    <MetricCard :label="$t('creator.new_followers')" :value="summary.new_followers ?? summary.followers" icon="user-01" />
                    <MetricCard :label="$t('creator.qualified_views')" :value="summary.qualified_views" icon="check-verified-02" />
                    <MetricCard :label="$t('creator.this_month_estimate')" :value="money(summary.estimated_earnings_cents)" icon="coins-stacked-01" />
                </div>
                <section class="rounded-2xl border border-bord-pr bg-bg-pr p-4 sm:p-5">
                    <h3 class="text-par-l font-medium leading-snug">{{ $t('creator.views') }}</h3>
                    <div v-if="chart.length && dashboardLoaded" ref="chartNode" class="mt-3 min-h-44" role="img" :aria-label="$t('creator.views_chart')"></div>
                    <div v-else-if="!dashboardLoaded && !dashboardError" class="mt-3 h-44 rounded-xl bg-fill-fv" role="status" :aria-label="$t('creator.loading')"></div>
                    <p v-else-if="dashboardError && !dashboardLoaded" class="mt-4 text-par-s leading-relaxed text-lab-sc" role="alert">{{ dashboardError }}</p>
                    <p v-else class="mt-4 text-par-s leading-relaxed text-lab-sc">{{ $t('creator.no_view_data') }}</p>
                </section>
            </section>

            <section v-if="tab === 'home' || tab === 'content'" class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-title-3 font-medium leading-snug">{{ $t('creator.content') }}</h2>
                    <div class="flex w-full flex-wrap gap-1 sm:w-auto sm:justify-end">
                        <WalletButton :label="$t('creator.post_video')" icon="plus-circle" secondary @click="$emit('create-post')" />
                        <WalletButton :label="$t('creator.create_story')" icon="image-01" secondary @click="$emit('create-story')" />
                    </div>
                </div>
                <div v-if="tab === 'content'" class="flex flex-wrap gap-3">
                    <label class="grid min-w-0 flex-1 gap-1 text-par-s leading-relaxed text-lab-sc">{{ $t('creator.type') }}
                        <select v-model="contentFilter" class="min-h-11 min-w-0 rounded-xl border border-bord-pr bg-bg-pr px-3 text-par-m text-lab-pr focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-brand-900">
                            <option value="all">{{ $t('creator.all_content') }}</option><option value="image">{{ $t('creator.images') }}</option><option value="video">{{ $t('creator.videos') }}</option><option value="text">{{ $t('creator.text') }}</option><option value="story">{{ $t('creator.stories') }}</option>
                        </select>
                    </label>
                    <label class="grid min-w-0 flex-1 gap-1 text-par-s leading-relaxed text-lab-sc">{{ $t('creator.sort') }}
                        <select v-model="contentSort" class="min-h-11 min-w-0 rounded-xl border border-bord-pr bg-bg-pr px-3 text-par-m text-lab-pr focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-brand-900">
                            <option value="recent">{{ $t('creator.newest') }}</option><option value="views">{{ $t('creator.most_viewed') }}</option><option value="engagement">{{ $t('creator.most_engaged') }}</option>
                        </select>
                    </label>
                </div>
                <div v-if="((tab === 'content' && libraryLoading) || (tab === 'home' && !dashboardLoaded && !dashboardError)) && !displayedContent.length" role="status" :aria-label="$t('creator.loading_content')" class="space-y-3">
                    <div v-for="item in 3" :key="`content-skeleton-${item}`" class="h-28 rounded-2xl border border-bord-pr bg-fill-fv"></div>
                </div>
                <p v-if="tab === 'content' && libraryError" class="rounded-xl border border-red-900/20 bg-red-900/5 px-3 py-2 text-par-s leading-relaxed text-red-900" role="alert">{{ libraryError }}</p>
                <article v-for="post in displayedContent" :key="`${post.content_type}-${post.id}`" class="relative isolate flex min-w-0 flex-col gap-3 rounded-2xl border border-bord-pr bg-bg-pr p-3 shadow-none sm:flex-row sm:items-center sm:gap-4 sm:p-4" :data-content-id="post.id" :data-content-type="post.content_type">
                    <RouterLink v-if="contentRoute(post)" :to="contentRoute(post)" class="absolute inset-0 z-10 rounded-2xl focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-900" :aria-label="$t('creator.open_content', { title: post.caption || post.type })" data-testid="content-card-link" />
                    <button v-else-if="post.content_type === 'story'" type="button" class="absolute inset-0 z-10 cursor-pointer rounded-2xl focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-900" :aria-label="$t('creator.open_story_insights', { title: post.caption || post.type })" data-testid="content-card-insights" @click.stop="showInsights(post)"></button>
                    <img v-if="post.preview_url" :src="post.preview_url" alt="" :class="['size-20 shrink-0 rounded-xl object-cover sm:size-24', contentRoute(post) ? 'pointer-events-none' : '']">
                    <div :class="['min-w-0 flex-1', contentRoute(post) ? 'pointer-events-none' : '']">
                        <p class="line-clamp-2 break-words text-par-m font-medium leading-snug text-lab-pr">{{ post.caption || post.type }}</p>
                        <p class="mt-2 text-par-s leading-relaxed text-lab-sc">{{ post.views }} {{ $t('creator.views').toLowerCase() }} · {{ post.engagement }} {{ $t('creator.engagement').toLowerCase() }} ({{ $t('creator.lifetime').toLowerCase() }})</p>
                        <p class="mt-1 text-par-s leading-relaxed text-lab-sc">{{ post.qualified_views }} {{ $t('creator.qualified_views').toLowerCase() }} · {{ post.content_type === 'story' ? $t('creator.stories') : post.type }}</p>
                        <p class="mt-1 text-par-s leading-relaxed text-lab-sc">{{ $t('creator.this_month_estimate') }}: <span class="font-medium text-lab-pr2">{{ money(post.estimated_earnings_cents) }}</span></p>
                    </div>
                    <WalletButton class="relative z-20 w-full sm:w-auto sm:self-center" :label="$t('creator.insights')" icon="bar-chart-12" secondary @click.stop="showInsights(post)" />
                </article>
                <p v-if="!displayedContent.length && !libraryLoading && !(tab === 'home' && !dashboardLoaded)" class="rounded-2xl border border-bord-pr bg-bg-pr p-5 text-par-m leading-relaxed text-lab-sc">{{ tab === 'home' ? $t('creator.content_empty') : $t('creator.no_content') }}</p>
                <WalletButton v-if="tab === 'content' && libraryHasMore" :label="$t('creator.load_more')" secondary :busy="libraryLoading" @click="loadLibrary(libraryPage + 1)" />
            </section>

            <section v-if="tab === 'community'" class="space-y-3">
                <h2 class="text-title-3 font-medium leading-snug">{{ $t('creator.community') }}</h2>
                <div v-if="!dashboardLoaded && !dashboardError" class="space-y-3" role="status" :aria-label="$t('creator.loading')">
                    <div class="h-28 rounded-2xl border border-bord-pr bg-fill-fv"></div>
                    <div class="h-16 rounded-2xl border border-bord-pr bg-fill-fv"></div>
                </div>
                <p v-else-if="dashboardError && !dashboardLoaded" class="rounded-xl border border-bord-pr bg-fill-fv px-3 py-2 text-par-s leading-relaxed text-lab-sc" role="alert">{{ dashboardError }}</p>
                <template v-else>
                <article v-for="(comment, index) in community.comments" :key="`comment-${index}`" class="min-w-0 rounded-2xl border border-bord-pr bg-bg-pr p-4">
                    <p class="text-par-m font-medium leading-snug">{{ comment.author || $t('creator.a_viewer') }}</p>
                    <p class="mt-1.5 break-words text-par-m leading-relaxed text-lab-pr2">{{ comment.content }}</p>
                    <RouterLink v-if="comment.post_url" :to="comment.post_url" class="mt-2 block line-clamp-1 text-par-s leading-relaxed text-brand-900 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-900">{{ $t('creator.on_post', { post: comment.post }) }}</RouterLink>
                    <p v-else class="mt-2 line-clamp-1 text-par-s leading-relaxed text-lab-sc">{{ $t('creator.on_post', { post: comment.post }) }}</p>
                </article>
                <p v-if="dashboardLoaded && !community.comments?.length" class="rounded-2xl border border-bord-pr bg-bg-pr p-5 text-par-m leading-relaxed text-lab-sc">{{ $t('creator.community_empty') }}</p>
                <h3 class="pt-2 text-par-l font-medium leading-snug">{{ $t('creator.new_followers') }}</h3>
                <div v-for="(follower, index) in community.followers" :key="`follower-${index}`" class="flex min-h-14 items-center gap-3 rounded-2xl border border-bord-pr bg-bg-pr px-3 py-2.5">
                    <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-fill-fv text-lab-sc" aria-hidden="true"><SvgIcon name="user-01" type="line" classes="size-5" /></span>
                    <span class="min-w-0 flex-1 truncate text-par-m font-medium text-lab-pr">{{ follower.name || follower.username }}</span>
                </div>
                </template>
            </section>

            <section v-if="tab === 'monetize'" class="space-y-4">
                <h2 class="text-title-3 font-medium leading-snug">{{ $t('creator.monetize') }}</h2>
                <section class="rounded-2xl border border-bord-pr bg-bg-pr p-4 sm:p-5">
                    <div class="flex items-start gap-3">
                        <span class="flex size-10 shrink-0 items-center justify-center rounded-xl border border-bord-pr bg-fill-fv text-lab-pr2" aria-hidden="true"><SvgIcon name="wallet-02" type="line" classes="size-5" /></span>
                        <h3 class="min-w-0 flex-1 pt-1 text-par-l font-medium leading-snug">{{ $t('creator.payout_account') }}</h3>
                    </div>
                    <p v-if="eligibility.payout_account?.status === 'pending'" class="mt-3 rounded-xl bg-fill-fv px-3 py-2.5 text-par-s leading-relaxed text-lab-sc">{{ $t('creator.payout_pending') }}</p>
                    <template v-else-if="eligibility.payout_account?.status === 'verified' && !payoutEditOpen">
                        <p class="mt-3 text-par-s leading-relaxed text-lab-sc">{{ $t('creator.payout_verified', { method: eligibility.payout_account.payment_method }) }}</p>
                        <WalletButton class="mt-3" :label="$t('creator.update_payout_account')" icon="pencil-line" secondary @click="payoutEditOpen = true" />
                    </template>
                    <template v-else>
                        <p v-if="eligibility.payout_account?.status === 'rejected'" class="mt-3 rounded-xl bg-fill-fv px-3 py-2.5 text-par-s leading-relaxed text-lab-pr2">{{ $t('creator.payout_rejected', { reason: eligibility.payout_account.review_reason || $t('creator.payout_rejected_default') }) }}</p>
                        <form v-if="eligibility.payout_methods?.length" class="mt-4 space-y-3" @submit.prevent="savePayoutAccount">
                            <label class="block text-par-s leading-relaxed text-lab-sc">{{ $t('creator.payout_method') }}
                                <select v-model="payoutMethod" required class="mt-1 min-h-11 w-full rounded-xl border border-bord-pr bg-bg-pr px-3 text-par-m text-lab-pr focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-brand-900">
                                    <option v-for="method in eligibility.payout_methods" :key="method" :value="method">{{ method }}</option>
                                </select>
                            </label>
                            <label class="block text-par-s leading-relaxed text-lab-sc">{{ $t('creator.payout_details') }}
                                <textarea v-model.trim="payoutDetails" required minlength="10" maxlength="4000" class="mt-1 min-h-24 w-full rounded-xl border border-bord-pr bg-bg-pr px-3 py-2 text-par-m leading-relaxed text-lab-pr focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-brand-900" :placeholder="$t('creator.payout_details_hint')"></textarea>
                            </label>
                            <p v-if="payoutError" class="rounded-xl border border-red-900/20 bg-red-900/5 px-3 py-2 text-par-s leading-relaxed text-red-900" role="alert">{{ payoutError }}</p>
                            <WalletButton type="submit" :label="payoutSubmitting ? $t('creator.submitting') : $t('creator.submit_payout_account')" :busy="payoutSubmitting" />
                        </form>
                        <p v-else class="mt-3 rounded-xl bg-fill-fv px-3 py-2.5 text-par-s leading-relaxed text-lab-sc">{{ $t('creator.payout_methods_unavailable') }}</p>
                    </template>
                </section>
                <section v-if="summary.budget_period" class="rounded-2xl border border-bord-pr bg-fill-fv p-4" aria-live="polite">
                    <p class="text-par-s leading-relaxed text-lab-pr2">
                        {{ summary.budget_period.locked
                            ? $t('creator.budget_locked', { budget: money(summary.budget_period.budget_cents, summary.budget_period.currency), date: summary.budget_period.settlement_date })
                            : $t('creator.budget_not_locked', { budget: money(summary.budget_period.budget_cents, summary.budget_period.currency) }) }}
                    </p>
                    <p v-if="summary.budget_period.locked" class="mt-2 text-par-s leading-relaxed text-lab-sc">{{ $t('creator.budget_next_month', { budget: money(summary.budget_period.next_month_budget_cents, summary.budget_period.currency) }) }}</p>
                </section>
                <div v-if="!dashboardLoaded && !dashboardError" class="grid grid-cols-2 gap-3" role="status" :aria-label="$t('creator.loading')">
                    <div v-for="item in 4" :key="`monetize-skeleton-${item}`" class="h-24 rounded-2xl border border-bord-pr bg-fill-fv"></div>
                </div>
                <div v-else-if="dashboardError && !dashboardLoaded" class="rounded-xl border border-bord-pr bg-fill-fv px-3 py-2 text-par-s leading-relaxed text-lab-sc" role="alert">{{ dashboardError }}</div>
                <div v-else class="grid grid-cols-2 gap-3">
                    <MetricCard :label="$t('creator.qualified_views')" :value="summary.qualified_views" icon="check-verified-02" />
                    <MetricCard :label="$t('creator.this_month_estimate')" :value="money(summary.estimated_earnings_cents)" icon="coins-stacked-01" />
                    <MetricCard :label="$t('creator.wallet_balance')" :value="walletMoney" icon="wallet-02" />
                    <MetricCard :label="$t('creator.settled_earnings')" :value="money(summary.settled_earnings_cents)" icon="credit-card-up" />
                </div>
                <div class="flex flex-wrap gap-2">
                    <WalletButton :label="$t('creator.open_wallet')" icon="wallet-02" @click="router.push('/wallet')" />
                    <WalletButton :label="$t('creator.withdraw')" icon="arrow-up-right" secondary @click="openWithdraw" />
                </div>
                <section v-if="Object.keys(summary.rejection_reasons || {}).length" class="mt-4 rounded-2xl border border-bord-pr bg-bg-pr p-4">
                    <h3 class="text-par-l font-medium leading-snug">{{ $t('creator.excluded_views') }}</h3>
                    <p v-for="(count, reason) in summary.rejection_reasons" :key="reason" class="mt-2 text-par-s leading-relaxed text-lab-sc">{{ reason }} · {{ count }}</p>
                </section>
                <form class="mt-4 space-y-3 rounded-2xl border border-bord-pr bg-bg-pr p-4 sm:p-5" @submit.prevent="submitAppeal">
                    <h3 class="text-par-l font-medium leading-snug">{{ $t('creator.appeal_title') }}</h3>
                    <textarea v-model.trim="appealReason" required minlength="10" maxlength="4000" class="min-h-24 w-full rounded-xl border border-bord-pr bg-bg-pr px-3 py-2 text-par-m leading-relaxed text-lab-pr focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-brand-900" :placeholder="$t('creator.appeal_reason')"></textarea>
                    <WalletButton type="submit" :label="$t('creator.submit_appeal')" :busy="appealSubmitting" />
                    <p v-if="appealMessage" class="rounded-xl bg-fill-fv px-3 py-2 text-par-s leading-relaxed text-lab-sc" role="status">{{ appealMessage }}</p>
                </form>
                <p v-if="historyError" class="rounded-xl border border-red-900/20 bg-red-900/5 px-3 py-2 text-par-s leading-relaxed text-red-900" role="alert">{{ historyError }}</p>
                <div v-if="historyLoading && !historyLoaded" role="status" class="h-20 rounded-2xl border border-bord-pr bg-fill-fv"></div>
                <section class="space-y-3 rounded-2xl border border-bord-pr bg-bg-pr p-4 sm:p-5" aria-labelledby="creator-appeal-history">
                    <h3 id="creator-appeal-history" class="text-par-l font-medium leading-snug">{{ $t('creator.appeal_history') }}</h3>
                    <article v-for="appeal in appeals" :key="`appeal-${appeal.id}`" class="rounded-xl border border-bord-pr bg-fill-fv p-3">
                        <div class="flex flex-wrap items-center justify-between gap-2"><span class="text-par-s font-medium capitalize text-lab-pr2">{{ appeal.status }}</span><time v-if="appeal.created_at" class="text-par-s text-lab-sc">{{ new Date(appeal.created_at).toLocaleDateString() }}</time></div>
                        <p class="mt-2 whitespace-pre-wrap break-words text-par-s leading-relaxed text-lab-pr2">{{ appeal.reason }}</p>
                        <p v-if="appeal.admin_note" class="mt-2 whitespace-pre-wrap break-words text-par-s leading-relaxed text-lab-sc">{{ $t('creator.appeal_admin_note', { note: appeal.admin_note }) }}</p>
                    </article>
                    <p v-if="historyLoaded && !appeals.length" class="text-par-s leading-relaxed text-lab-sc">{{ $t('creator.history_empty') }}</p>
                </section>
                <section class="space-y-3 rounded-2xl border border-bord-pr bg-bg-pr p-4 sm:p-5" aria-labelledby="creator-adjustment-history">
                    <h3 id="creator-adjustment-history" class="text-par-l font-medium leading-snug">{{ $t('creator.adjustment_history') }}</h3>
                    <article v-for="adjustment in adjustments" :key="`adjustment-${adjustment.id}`" class="rounded-xl border border-bord-pr bg-fill-fv p-3">
                        <p class="text-par-m font-medium tabular-nums text-lab-pr">{{ Number(adjustment.amount_cents) < 0 ? '−' : '+' }}{{ money(Math.abs(Number(adjustment.amount_cents)), adjustment.currency) }}</p>
                        <p class="mt-1 whitespace-pre-wrap break-words text-par-s leading-relaxed text-lab-pr2">{{ adjustment.reason }}</p>
                        <time v-if="adjustment.created_at" class="mt-2 block text-par-s text-lab-sc">{{ new Date(adjustment.created_at).toLocaleString() }}</time>
                    </article>
                    <p v-if="historyLoaded && !adjustments.length" class="text-par-s leading-relaxed text-lab-sc">{{ $t('creator.history_empty') }}</p>
                </section>
            </section>
            </template>
        </template>

        <WalletDialog :open="insightsOpen" flat instant-close :title="$t('creator.post_insights')" icon="bar-chart-12" @close="closeInsights">
                <div class="mt-4 flex gap-3 rounded-xl border border-bord-pr bg-fill-fv p-3">
                    <img v-if="insights.preview_url" :src="insights.preview_url" alt="" class="size-20 shrink-0 rounded-xl object-cover">
                    <div class="min-w-0 self-center"><p class="line-clamp-2 text-par-m font-medium leading-snug">{{ insights.caption || insights.type }}</p><p v-if="insights.published_at" class="mt-1 text-par-s leading-relaxed text-lab-sc">{{ new Date(insights.published_at).toLocaleString() }}</p></div>
                </div>
                <p v-if="insightsError" class="mt-3 rounded-xl border border-red-900/20 bg-red-900/5 px-3 py-2 text-par-s leading-relaxed text-red-900" role="alert">{{ insightsError }}</p>
                <WalletButton v-if="insightsError && insightsPost" class="mt-2" :label="$t('labels.retry')" secondary @click="requestInsights(insightsPost, false)" />
                <p v-else-if="insightsLoading" class="mt-3 text-par-s leading-relaxed text-lab-sc" role="status">{{ $t('creator.loading') }}</p>
                <div v-if="!insightsLoaded && !insightsError" class="mt-4 grid grid-cols-2 gap-3" role="status" :aria-label="$t('creator.loading')">
                    <div v-for="item in 8" :key="`insight-skeleton-${item}`" class="h-24 rounded-2xl border border-bord-pr bg-fill-fv"></div>
                </div>
                <template v-else-if="insightsLoaded">
                <div class="mt-4 grid grid-cols-2 gap-3">
                    <MetricCard v-if="insights.reach !== undefined" :label="$t('creator.reach')" :value="insights.reach" icon="users-01" />
                    <MetricCard :label="$t('creator.views')" :value="insights.views" icon="eye" />
                    <MetricCard :label="$t('creator.viewers')" :value="insights.viewers" icon="users-01" />
                    <MetricCard :label="$t('creator.qualified_views')" :value="insights.qualified_views" icon="check-verified-02" />
                    <MetricCard :label="$t('creator.estimated_earnings')" :value="money(insights.earnings_cents)" icon="coins-stacked-01" />
                    <MetricCard :label="$t('creator.engagement')" :value="insights.engagement" icon="heart-rounded" />
                    <MetricCard :label="$t('creator.shares')" :value="insights.shares" icon="share-06" />
                    <MetricCard :label="$t('creator.comments')" :value="insights.comments" icon="message-circle-02" />
                    <MetricCard v-if="insights.saves !== undefined" :label="$t('creator.saves')" :value="insights.saves" icon="bookmark" />
                </div>
                <div v-if="insights.traffic?.length" class="mt-4 rounded-xl border border-bord-pr p-3"><h3 class="text-par-l font-medium leading-snug">{{ $t('creator.traffic') }}</h3><p v-for="source in insights.traffic" :key="source.source" class="mt-2 text-par-s leading-relaxed text-lab-sc">{{ source.source }} · {{ source.views }} {{ $t('creator.views').toLowerCase() }}</p></div>
                <div v-if="insights.share_sources?.length" class="mt-4 rounded-xl border border-bord-pr p-3"><h3 class="text-par-l font-medium leading-snug">{{ $t('creator.share_sources') }}</h3><p v-for="source in insights.share_sources" :key="source.source" class="mt-2 text-par-s leading-relaxed text-lab-sc">{{ source.source }} · {{ source.shares }} {{ $t('creator.shares').toLowerCase() }}</p></div>
                <div v-if="insights.audience" class="mt-4 grid grid-cols-2 gap-3">
                    <MetricCard :label="$t('creator.followers_audience')" :value="insights.audience.followers" icon="user-01" />
                    <MetricCard :label="$t('creator.non_followers_audience')" :value="insights.audience.non_followers" icon="users-01" />
                </div>
                <div v-if="insights.video_metrics" class="mt-4 grid grid-cols-2 gap-3">
                    <MetricCard :label="$t('creator.three_second_views')" :value="insights.video_metrics.three_second_views" icon="clock-check" />
                    <MetricCard :label="$t('creator.average_watch_time')" :value="`${insights.video_metrics.average_watch_time_seconds}s`" icon="clock-check" />
                    <MetricCard :label="$t('creator.completions')" :value="insights.video_metrics.completions" icon="check-verified-02" />
                    <MetricCard :label="$t('creator.completion_rate')" :value="`${Math.round(insights.video_metrics.completion_rate * 100)}%`" icon="check-verified-02" />
                </div>
                <div v-if="insights.demographics" class="mt-4 rounded-xl border border-bord-pr p-3"><h3 class="text-par-l font-medium leading-snug">{{ $t('creator.demographics') }}</h3><p class="mt-2 text-par-s leading-relaxed text-lab-sc">{{ demographicText(insights.demographics) }}</p></div>
                <div class="mt-4 rounded-xl border border-bord-pr p-3"><h3 class="text-par-l font-medium leading-snug">{{ $t('creator.reactions') }}</h3><p class="mt-2 text-par-s leading-relaxed text-lab-sc">{{ insights.reactions?.map((reaction) => `${reactionEmoji(reaction.id)} ${reaction.count}`).join(' · ') || $t('creator.no_reactions') }}</p></div>
                <p class="mt-4 text-par-s leading-relaxed text-lab-sc">{{ $t('creator.qualified_view_note') }}</p>
                </template>
        </WalletDialog>
    </div>
</template>

<script setup>
import { computed, defineComponent, h, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { clearCreatorSnapshots, readCreatorSnapshot, writeCreatorSnapshot } from '@/kernel/services/cache/creator-dashboard-cache.js';
import BRD from '@/kernel/websockets/brd/index.js';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
import WalletButton from '@/kernel/vue/components/wallet/WalletButton.vue';
import WalletDialog from '@/kernel/vue/components/wallet/WalletDialog.vue';

defineEmits(['create-post', 'create-story']);

const authUserId = String(typeof window === 'undefined'
    ? 'guest'
    : (window.__zulorsBoot?.authUserId ?? window.__zulorsBoot?.serverAuthUserId ?? 'guest'));
const readSnapshot = (key) => readCreatorSnapshot(authUserId, key);
const writeSnapshot = (key, data) => writeCreatorSnapshot(authUserId, key, data);
const clearSnapshots = () => clearCreatorSnapshots(authUserId);
const emptyDashboard = () => ({ summary: {}, content: [], chart: [], community: { comments: [], followers: [] } });
const cachedStatus = readSnapshot('status');
const cachedDashboard = readSnapshot('dashboard:30');
const cachedHomeLibrary = readSnapshot('content:30:all:recent:1');

const MetricCard = defineComponent({
    props: { label: String, value: [String, Number], icon: String },
    setup(props) {
        return () => h('article', { class: 'min-w-0 rounded-2xl border border-bord-pr bg-bg-pr p-3 shadow-none sm:p-4' }, [
            h('div', { class: 'flex items-start gap-2.5' }, [
                h('span', { class: 'flex size-9 shrink-0 items-center justify-center rounded-lg border border-bord-pr bg-fill-fv text-lab-pr2', 'aria-hidden': 'true' }, [
                    h(SvgIcon, { name: props.icon, type: 'line', classes: 'size-4' }),
                ]),
                h('span', { class: 'min-w-0 pt-0.5 text-par-s leading-relaxed text-lab-sc' }, props.label),
            ]),
            h('p', { class: 'mt-3 wrap-anywhere text-title-3 font-medium leading-tight tabular-nums text-lab-pr' }, String(props.value ?? 0)),
        ]);
    },
});

const eligibility = ref(cachedStatus || { enabled: false, minimum_followers: 500, followers: 0, can_apply: false, application: null });
const router = useRouter();
const contentRoute = (item) => {
    if(item.content_type === 'post' && item.hash_id) {
        return { name: 'publication_index', params: { hash_id: item.hash_id } };
    }
    if(item.content_type === 'story' && item.story_uuid) {
        return { name: 'stories_index', params: { story_uuid: item.story_uuid } };
    }
    return null;
};
const dashboard = ref(cachedDashboard || emptyDashboard());
const days = ref(30);
const tab = ref('home');
const loading = ref(!cachedStatus);
const statusLoaded = ref(Boolean(cachedStatus));
const dashboardLoaded = ref(Boolean(cachedDashboard));
const dashboardLoading = ref(false);
const dashboardError = ref('');
const applying = ref(false);
const payoutSubmitting = ref(false);
const payoutMethod = ref('');
const payoutDetails = ref('');
const payoutError = ref('');
const payoutEditOpen = ref(false);
const appealSubmitting = ref(false);
const appealReason = ref('');
const appealMessage = ref('');
const appeals = ref([]);
const adjustments = ref([]);
const historyLoading = ref(false);
const historyLoaded = ref(false);
const historyError = ref('');
const error = ref('');
const statusError = ref('');
const insights = ref({});
const insightsPost = ref(null);
const insightsOpen = ref(false);
const insightsLoaded = ref(false);
const insightsLoading = ref(false);
const insightsError = ref('');
const chartNode = ref(null);
let apexChart = null;
let apexChartNode = null;
let apexChartConstructor = null;
let apexChartModulePromise = null;
let statusInterval = null;
let statusRefreshPromise = null;
let dashboardRequestId = 0;
let libraryRequestId = 0;
let insightsRequestId = 0;
let libraryPendingKey = null;
let insightsPendingKey = null;
let dashboardRefreshQueued = false;
let libraryRefreshQueued = false;
let insightsRefreshQueued = false;
let historyRequestId = 0;
let realtimeRefreshTimer = null;
let creatorEventChannel = null;
let disposed = false;
const approved = computed(() => eligibility.value.application?.status === 'approved');
const earningGateMessage = computed(() => {
    if(!eligibility.value.enabled) return __t('creator.earnings_paused');
    const payout = eligibility.value.payout_account;
    if(payout?.status === 'pending') return __t('creator.payout_pending');
    if(payout?.status === 'rejected') return __t('creator.payout_rejected', { reason: payout.review_reason || __t('creator.payout_rejected_default') });
    if(payout?.status !== 'verified') return __t('creator.payout_required');
    if(eligibility.value.wallet_currency !== eligibility.value.budget_currency) {
        return __t('creator.wallet_currency_required', { budget: eligibility.value.budget_currency, wallet: eligibility.value.wallet_currency || 'no currency' });
    }
    return __t('creator.earnings_paused');
});
const progress = computed(() => Math.min(100, eligibility.value.followers / Math.max(1, eligibility.value.minimum_followers) * 100));
const progressPercent = computed(() => Number(progress.value.toFixed(1)));
const remainingFollowers = computed(() => Math.max(0, eligibility.value.minimum_followers - eligibility.value.followers));
const summary = computed(() => dashboard.value.summary || {});
const content = computed(() => dashboard.value.content || []);
const contentFilter = ref('all');
const contentSort = ref('recent');
const libraryItems = ref(cachedHomeLibrary?.items || []);
const libraryPage = ref(cachedHomeLibrary ? 1 : 0);
const libraryHasMore = ref(Boolean(cachedHomeLibrary?.has_more));
const libraryLoading = ref(false);
const libraryError = ref('');
const displayedContent = computed(() => {
    return tab.value === 'home' ? content.value.slice(0, 3) : libraryItems.value;
});
const chart = computed(() => dashboard.value.chart || []);
const community = computed(() => dashboard.value.community || { comments: [], followers: [] });
const walletMoney = computed(() => `${Number(summary.value.wallet_balance || 0).toLocaleString()} ${summary.value.wallet_currency || ''}`.trim());
const tabs = [
    { key: 'home', label: 'creator.home' },
    { key: 'analytics', label: 'creator.analytics' },
    { key: 'content', label: 'creator.content' },
    { key: 'community', label: 'creator.community' },
    { key: 'monetize', label: 'creator.monetize' },
];
const reactionEmoji = (id) => {
    try { return String.fromCodePoint(...String(id).split('-').map((part) => parseInt(part, 16))); }
    catch { return id; }
};
const openWithdraw = () => window.location.assign('/business/wallet/cashouts/new');
const demographicText = (demographics) => Object.entries(demographics || {}).flatMap(([group, values]) => Object.entries(values || {}).map(([key, count]) => `${group}: ${key} (${count})`)).join(' · ');

const themeColor = (className) => {
    const probe = document.createElement('span');
    probe.className = className;
    probe.style.position = 'absolute';
    probe.style.visibility = 'hidden';
    document.body.appendChild(probe);
    const color = getComputedStyle(probe).color;
    probe.remove();
    return color;
};

const renderChart = async () => {
    await nextTick();
    if(disposed) return;
    if(apexChart && apexChartNode !== chartNode.value) {
        apexChart.destroy();
        apexChart = null;
        apexChartNode = null;
    }
    if(! chartNode.value || ! chart.value.length) return;
    const node = chartNode.value;
    if(!apexChartConstructor) {
        apexChartModulePromise ||= import('apexcharts').then((module) => {
            apexChartConstructor = module.default;
            return apexChartConstructor;
        }).catch(() => {
            apexChartModulePromise = null;
            return null;
        });
        await apexChartModulePromise;
    }
    if(disposed || !apexChartConstructor || node !== chartNode.value) return;
    const options = {
        chart: { type: 'area', height: 190, toolbar: { show: false }, zoom: { enabled: false }, fontFamily: 'inherit', foreColor: themeColor('text-lab-sc'), background: 'transparent' },
        series: [{ name: 'Views', data: chart.value.map((point) => point.views) }],
        xaxis: { categories: chart.value.map((point) => point.date), labels: { hideOverlappingLabels: true, trim: true } },
        yaxis: { min: 0, forceNiceScale: true },
        colors: [themeColor('text-brand-900')],
        stroke: { curve: 'smooth', width: 2 },
        fill: { type: 'solid', opacity: 0.12 },
        dataLabels: { enabled: false },
        grid: { borderColor: themeColor('border-bord-pr'), strokeDashArray: 3 },
        tooltip: { theme: document.documentElement.classList.contains('dark') ? 'dark' : 'light' },
    };
    if(apexChart) {
        await apexChart.updateOptions(options);
        return;
    }
    apexChart = new apexChartConstructor(node, options);
    apexChartNode = node;
    await apexChart.render();
};

const clearProtectedData = () => {
    clearSnapshots();
    dashboardRequestId++;
    libraryRequestId++;
    dashboard.value = emptyDashboard();
    dashboardLoaded.value = false;
    dashboardLoading.value = false;
    dashboardError.value = '';
    libraryItems.value = [];
    libraryLoading.value = false;
    libraryPendingKey = null;
    dashboardRefreshQueued = false;
    libraryRefreshQueued = false;
    insightsRefreshQueued = false;
    historyRequestId++;
    appeals.value = [];
    adjustments.value = [];
    historyLoaded.value = false;
    historyLoading.value = false;
    historyError.value = '';
    if(insightsOpen.value) closeInsights();
};

const loadStatus = async (refreshDashboard = true) => {
    if(statusRefreshPromise) return statusRefreshPromise;

    statusRefreshPromise = (async () => {
        const wasApproved = approved.value;
        const response = await colibriAPI().creator().getFrom('status');
        const nextEligibility = response.data.data;
        const approvalRevoked = wasApproved && nextEligibility.application?.status !== 'approved';
        if(approvalRevoked) clearProtectedData();
        eligibility.value = nextEligibility;
        statusLoaded.value = true;
        writeSnapshot('status', eligibility.value);
        if(!payoutMethod.value) payoutMethod.value = eligibility.value.payout_methods?.[0] || '';
        statusError.value = '';
        if(approved.value && (refreshDashboard || !wasApproved)) void load(days.value);
    })();

    try {
        await statusRefreshPromise;
    } finally {
        statusRefreshPromise = null;
    }
};

const load = async (range = days.value) => {
    if(dashboardLoading.value && range === days.value) {
        dashboardRefreshQueued = true;
        return;
    }
    days.value = range;
    const requestId = ++dashboardRequestId;
    const cached = readSnapshot(`dashboard:${range}`);
    if(cached) {
        dashboard.value = cached;
        dashboardLoaded.value = true;
    } else {
        dashboardLoaded.value = false;
    }
    dashboardLoading.value = true;
    dashboardError.value = '';
    try {
        const response = await colibriAPI().creator().params({ days: range }).getFrom('dashboard');
        if(requestId !== dashboardRequestId || range !== days.value) return;
        dashboard.value = response.data.data;
        dashboardLoaded.value = true;
        writeSnapshot(`dashboard:${range}`, dashboard.value);
        dashboardError.value = '';
    } catch (requestError) {
        if(requestId !== dashboardRequestId) return;
        dashboardError.value = __t('creator.dashboard_load_failed');
        if([401, 403, 419].includes(Number(requestError?.response?.status || 0))) {
            clearProtectedData();
            statusLoaded.value = false;
            statusError.value = requestError?.response?.data?.message || __t('creator.status_load_failed');
        }
    } finally {
        if(requestId === dashboardRequestId) {
            dashboardLoading.value = false;
            if(dashboardRefreshQueued) {
                dashboardRefreshQueued = false;
                if(approved.value && !disposed) void load(days.value);
            }
        }
    }
};

const loadLibrary = async (page = 1) => {
    const queryKey = `content:${days.value}:${contentFilter.value}:${contentSort.value}:${page}`;
    if(libraryPendingKey === queryKey) {
        libraryRefreshQueued = true;
        return;
    }
    const requestId = ++libraryRequestId;
    const cached = page === 1 ? readSnapshot(queryKey) : null;
    if(cached) {
        libraryItems.value = cached.items || [];
        libraryPage.value = 1;
        libraryHasMore.value = Boolean(cached.has_more);
    } else if(page === 1) {
        libraryItems.value = [];
        libraryPage.value = 0;
        libraryHasMore.value = false;
    }
    libraryLoading.value = !cached || page > 1;
    libraryPendingKey = queryKey;
    libraryError.value = '';
    try {
        const response = await colibriAPI().creator().params({ days: days.value, type: contentFilter.value, sort: contentSort.value, page }).getFrom('content');
        if(requestId !== libraryRequestId) return;
        const result = response.data.data;
        libraryItems.value = page === 1 ? result.items : [...libraryItems.value, ...result.items];
        libraryPage.value = page;
        libraryHasMore.value = result.has_more;
        if(page === 1) writeSnapshot(queryKey, result);
    } catch (requestError) {
        if(requestId !== libraryRequestId) return;
        libraryError.value = __t('creator.content_load_failed');
        if([401, 403, 419].includes(Number(requestError?.response?.status || 0))) {
            clearProtectedData();
            void loadStatus(false).catch(handleStatusFailure);
        }
    } finally {
        if(requestId === libraryRequestId) {
            libraryLoading.value = false;
            libraryPendingKey = null;
            if(libraryRefreshQueued) {
                libraryRefreshQueued = false;
                if(approved.value && tab.value === 'content' && !disposed) void loadLibrary(1);
            }
        }
    }
};

const apply = async () => {
    applying.value = true;
    error.value = '';
    try {
        await colibriAPI().creator().sendTo('apply');
        await loadStatus();
    } catch (requestError) {
        error.value = requestError?.response?.data?.message || __t('creator.application_failed');
    } finally {
        applying.value = false;
    }
};

const savePayoutAccount = async () => {
    payoutSubmitting.value = true;
    payoutError.value = '';
    try {
        await colibriAPI().creator().with({ payment_method: payoutMethod.value, details: payoutDetails.value }).sendTo('payout-account');
        payoutDetails.value = '';
        payoutEditOpen.value = false;
        await loadStatus();
    } catch (requestError) {
        payoutError.value = requestError?.response?.data?.message || __t('creator.payout_submit_failed');
    } finally {
        payoutSubmitting.value = false;
    }
};

const retryStatus = async () => {
    statusError.value = '';
    if(!statusLoaded.value) loading.value = true;
    try {
        await loadStatus();
    } catch (requestError) {
        handleStatusFailure(requestError);
    } finally {
        loading.value = false;
    }
};

const handleStatusFailure = (requestError) => {
    statusError.value = requestError?.response?.data?.message || __t('creator.status_load_failed');
    if([401, 403, 419].includes(Number(requestError?.response?.status || 0))) {
        clearProtectedData();
        eligibility.value = { enabled: false, minimum_followers: 500, followers: 0, can_apply: false, application: null };
        statusLoaded.value = false;
    }
};

const refreshCreatorData = () => {
    if(document.visibilityState !== 'visible' || !navigator.onLine) return;
    void loadStatus(false).catch(handleStatusFailure);
    if(approved.value) {
        void load(days.value);
        if(tab.value === 'content') void loadLibrary(1);
        if(tab.value === 'monetize') void loadMonetizationHistory();
        if(insightsOpen.value && insightsPost.value) void requestInsights(insightsPost.value, false);
    }
};

const queueCreatorRefresh = () => {
    if(realtimeRefreshTimer) window.clearTimeout(realtimeRefreshTimer);
    realtimeRefreshTimer = window.setTimeout(() => {
        realtimeRefreshTimer = null;
        refreshCreatorData();
    }, 150);
};

const submitAppeal = async () => {
    appealSubmitting.value = true;
    appealMessage.value = '';
    try {
        await colibriAPI().creator().with({ reason: appealReason.value }).sendTo('appeals');
        appealReason.value = '';
        appealMessage.value = __t('creator.appeal_submitted');
        await loadMonetizationHistory();
    } catch (requestError) {
        error.value = requestError?.response?.data?.message || __t('creator.application_failed');
    } finally {
        appealSubmitting.value = false;
    }
};

const loadMonetizationHistory = async () => {
    if(!approved.value) return;
    const requestId = ++historyRequestId;
    historyLoading.value = true;
    historyError.value = '';
    const results = await Promise.allSettled([
        colibriAPI().creator().getFrom('appeals'),
        colibriAPI().creator().getFrom('adjustments'),
    ]);
    if(requestId !== historyRequestId) return;
    const failedRequest = results.find((result) => result.status === 'rejected');
    if([401, 403, 419].includes(Number(failedRequest?.reason?.response?.status || 0))) {
        clearProtectedData();
        statusLoaded.value = false;
        void loadStatus(false).catch(handleStatusFailure);
        return;
    }
    if(results[0].status === 'fulfilled') appeals.value = results[0].value.data.data || [];
    if(results[1].status === 'fulfilled') adjustments.value = results[1].value.data.data || [];
    if(results.some((result) => result.status === 'rejected')) historyError.value = __t('creator.history_load_failed');
    historyLoaded.value = results.some((result) => result.status === 'fulfilled');
    historyLoading.value = false;
};

const insightCacheKey = (post) => `insights:${post.content_type}:${post.id}:${days.value}`;

const requestInsights = async (post, openDialog = true) => {
    if(openDialog) {
        insightsOpen.value = true;
        insightsPost.value = post;
        const cached = readSnapshot(insightCacheKey(post));
        insights.value = cached || post;
        insightsLoaded.value = Boolean(cached);
    }
    const queryKey = insightCacheKey(post);
    if(insightsLoading.value && insightsPendingKey === queryKey) {
        insightsRefreshQueued = true;
        return;
    }
    const requestId = ++insightsRequestId;
    insightsPendingKey = queryKey;
    insightsLoading.value = true;
    insightsError.value = '';
    try {
        const endpoint = post.content_type === 'story' ? `stories/${post.id}/insights` : `posts/${post.id}/insights`;
        const response = await colibriAPI().creator().params({ days: days.value }).getFrom(endpoint);
        if(requestId !== insightsRequestId) return;
        insights.value = response.data.data;
        insightsLoaded.value = true;
        writeSnapshot(queryKey, insights.value);
    } catch (requestError) {
        if(requestId !== insightsRequestId) return;
        insightsError.value = __t('creator.insights_load_failed');
        if([401, 403, 419].includes(Number(requestError?.response?.status || 0))) {
            clearProtectedData();
            void loadStatus(false).catch(handleStatusFailure);
        }
    } finally {
        if(requestId === insightsRequestId) {
            insightsLoading.value = false;
            insightsPendingKey = null;
            if(insightsRefreshQueued) {
                insightsRefreshQueued = false;
                if(insightsOpen.value && !disposed) void requestInsights(post, false);
            }
        }
    }
};

const showInsights = (post) => { void requestInsights(post, true); };
const closeInsights = () => {
    insightsOpen.value = false;
    insightsRequestId++;
    insightsLoading.value = false;
    insightsPendingKey = null;
    insightsRefreshQueued = false;
    insightsError.value = '';
};

const money = (cents = 0, currency = summary.value.wallet_currency || '') => `${currency || ''} ${(Number(cents || 0) / 100).toFixed(2)}`.trim();

const onVisibilityChange = () => {
    if(document.visibilityState === 'visible') refreshCreatorData();
};
const onConnectionState = (event) => {
    const state = event?.detail?.current || event?.detail?.state;
    if(state === BRD.connectionStates.CONNECTED || event?.detail?.connected === true) {
        if(!creatorEventChannel && authUserId !== 'guest') {
            creatorEventChannel = BRD.listen('AUTH_USER', [authUserId], 'CREATOR_DASHBOARD_UPDATED', onCreatorDashboardUpdate);
        }
        refreshCreatorData();
    }
};
const onCreatorDashboardUpdate = () => queueCreatorRefresh();

onMounted(() => {
    window.addEventListener('zulors:follow-state-changed', queueCreatorRefresh);
    window.addEventListener('online', refreshCreatorData);
    window.addEventListener(BRD.connectionEvent, onConnectionState);
    document.addEventListener('visibilitychange', onVisibilityChange);
    if(authUserId !== 'guest') creatorEventChannel = BRD.listen('AUTH_USER', [authUserId], 'CREATOR_DASHBOARD_UPDATED', onCreatorDashboardUpdate);
    void loadStatus().catch(handleStatusFailure).finally(() => { loading.value = false; });
    statusInterval = window.setInterval(refreshCreatorData, 15000);
});

watch([tab, loading], () => renderChart());
watch([tab, contentFilter, contentSort, days], () => {
    if(tab.value === 'content') loadLibrary(1);
    if(tab.value === 'monetize') void loadMonetizationHistory();
}, { flush: 'sync' });
watch(chart, () => renderChart(), { deep: true });
onUnmounted(() => {
    disposed = true;
    window.removeEventListener('zulors:follow-state-changed', queueCreatorRefresh);
    window.removeEventListener('online', refreshCreatorData);
    window.removeEventListener(BRD.connectionEvent, onConnectionState);
    document.removeEventListener('visibilitychange', onVisibilityChange);
    if(statusInterval) window.clearInterval(statusInterval);
    if(realtimeRefreshTimer) window.clearTimeout(realtimeRefreshTimer);
    if(authUserId !== 'guest') BRD.stopListening('AUTH_USER', [authUserId], 'CREATOR_DASHBOARD_UPDATED', onCreatorDashboardUpdate);
    apexChart?.destroy();
    apexChart = null;
});
</script>
