<template>
    <div class="space-y-5 text-lab-pr">
        <div v-if="loading" role="status" class="rounded-xl border border-bord-pr bg-bg-pr p-5 text-par-m text-lab-sc">{{ $t('creator.loading') }}</div>
        <div v-else-if="statusError || error" class="rounded-xl border border-bord-pr bg-bg-pr p-5 text-par-m text-lab-sc" role="status">
            <p>{{ statusError || error }}</p>
            <WalletButton v-if="statusError" class="mt-4" :label="$t('labels.retry')" secondary @click="retryStatus" />
        </div>
        <template v-else>
            <section class="rounded-xl border border-bord-pr bg-bg-pr p-5">
                <h2 class="text-title-3 font-semibold">{{ $t('creator.monetization') }}</h2>
                <p class="mt-2 text-par-m text-lab-sc">{{ eligibility.followers }} / {{ eligibility.minimum_followers }} {{ $t('creator.followers').toLowerCase() }}</p>
                <div class="mt-3 h-2 overflow-hidden rounded-full bg-fill-qt" role="progressbar" :aria-label="$t('creator.monetization')" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="progressPercent">
                    <div class="h-full rounded-full bg-brand-900" :style="{ width: `${progress}%` }"></div>
                </div>
                <p class="mt-2 text-par-s text-lab-sc">{{ $t('creator.follower_progress', { percent: progressPercent }) }}</p>
                <p v-if="remainingFollowers > 0" class="mt-3 text-par-m text-lab-sc">{{ $t('creator.followers_remaining', { count: remainingFollowers }) }}</p>
                <p v-else class="mt-3 text-par-m text-lab-sc">{{ $t('creator.follower_target_reached') }}</p>
                <p v-if="eligibility.application?.status === 'pending'" class="mt-3 text-par-m text-lab-pr2">{{ $t('creator.pending_review') }}</p>
                <p v-else-if="eligibility.application?.status === 'rejected'" class="mt-3 text-par-m text-lab-pr2">{{ eligibility.application.reason || $t('creator.rejected') }}</p>
                <p v-else-if="eligibility.application?.status === 'suspended'" class="mt-3 text-par-m text-lab-pr2">{{ $t('creator.suspended') }}</p>
                <p v-else-if="!eligibility.enabled" class="mt-3 text-par-m text-lab-sc">{{ $t('creator.program_closed') }}</p>
                <p v-else-if="!approved && !eligibility.can_apply" class="mt-3 text-par-m text-lab-sc">{{ $t('creator.reach_requirement') }}</p>
                <WalletButton v-if="eligibility.can_apply" class="mt-5" :label="applying ? $t('creator.submitting') : $t('creator.apply')" :busy="applying" @click="apply" />
            </section>
            <template v-if="approved">
            <div v-if="!eligibility.earning_eligible" class="rounded-xl border border-bord-pr bg-bg-pr p-4 text-par-m text-lab-sc" role="status">
                <p>{{ earningGateMessage }}</p>
                <WalletButton v-if="tab !== 'monetize'" class="mt-3" :label="$t('creator.payout_setup')" secondary @click="tab = 'monetize'" />
            </div>
            <nav class="flex gap-2 overflow-x-auto pb-1" aria-label="Creator dashboard sections">
                <button v-for="item in tabs" :key="item.key" type="button" class="min-h-10 shrink-0 rounded-full border px-4 text-par-s font-medium" :class="tab === item.key ? 'border-brand-900 bg-brand-900 text-white' : 'border-bord-pr bg-bg-pr text-lab-pr2'" @click="tab = item.key">{{ $t(item.label) }}</button>
            </nav>

            <section v-if="tab === 'home' || tab === 'analytics'" class="space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-title-3 font-semibold">{{ tab === 'home' ? $t('creator.overview') : $t('creator.analytics') }}</h2>
                    <div class="flex gap-1 rounded-full bg-fill-qt p-1">
                        <button v-for="range in [30, 14, 7]" :key="range" type="button" class="min-h-11 whitespace-nowrap rounded-full px-3 py-2 text-par-s" :class="days === range ? 'bg-bg-pr font-medium text-lab-pr shadow-sm' : 'text-lab-sc'" @click="load(range)">{{ range }} {{ $t('creator.days') }}</button>
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-3 lg:grid-cols-3">
                    <MetricCard :label="$t('creator.views')" :value="summary.views" icon="eye" />
                    <MetricCard :label="$t('creator.viewers')" :value="summary.viewers" icon="users-01" />
                    <MetricCard :label="$t('creator.engagement')" :value="summary.engagement" icon="heart-rounded" />
                    <MetricCard :label="$t('creator.followers')" :value="summary.followers" icon="user-01" />
                    <MetricCard :label="$t('creator.qualified_views')" :value="summary.qualified_views" icon="check-verified-02" />
                    <MetricCard :label="$t('creator.this_month_estimate')" :value="money(summary.estimated_earnings_cents)" icon="coins-stacked-01" />
                </div>
                <section class="rounded-xl border border-bord-pr bg-bg-pr p-4">
                    <h3 class="text-par-l font-semibold">{{ $t('creator.views') }}</h3>
                    <div v-if="chart.length" ref="chartNode" class="mt-3 min-h-44" role="img" :aria-label="$t('creator.views_chart')"></div>
                    <p v-else class="mt-4 text-par-s text-lab-sc">{{ $t('creator.no_view_data') }}</p>
                </section>
            </section>

            <section v-if="tab === 'home' || tab === 'content'" class="space-y-3">
                <div class="flex items-center justify-between gap-3">
                    <h2 class="text-title-3 font-semibold">{{ $t('creator.content') }}</h2>
                    <div class="flex gap-2">
                        <WalletButton :label="$t('creator.post_video')" secondary @click="$emit('create-post')" />
                        <WalletButton :label="$t('creator.create_story')" secondary @click="$emit('create-story')" />
                    </div>
                </div>
                <div v-if="tab === 'content'" class="flex flex-wrap gap-2">
                    <label class="text-par-s text-lab-sc">{{ $t('creator.type') }}
                        <select v-model="contentFilter" class="ml-2 min-h-10 rounded-lg border border-bord-pr bg-bg-pr px-3 text-lab-pr">
                            <option value="all">{{ $t('creator.all_content') }}</option><option value="image">{{ $t('creator.images') }}</option><option value="video">{{ $t('creator.videos') }}</option><option value="text">{{ $t('creator.text') }}</option><option value="story">{{ $t('creator.stories') }}</option>
                        </select>
                    </label>
                    <label class="text-par-s text-lab-sc">{{ $t('creator.sort') }}
                        <select v-model="contentSort" class="ml-2 min-h-10 rounded-lg border border-bord-pr bg-bg-pr px-3 text-lab-pr">
                            <option value="recent">{{ $t('creator.newest') }}</option><option value="views">{{ $t('creator.most_viewed') }}</option><option value="engagement">{{ $t('creator.most_engaged') }}</option>
                        </select>
                    </label>
                </div>
                <p v-if="tab === 'content' && libraryLoading" role="status" class="text-par-s text-lab-sc">{{ $t('creator.loading_content') }}</p>
                <p v-if="tab === 'content' && libraryError" class="text-par-s text-red-600" role="alert">{{ libraryError }}</p>
                <article v-for="post in displayedContent" :key="`${post.content_type}-${post.id}`" class="flex gap-3 rounded-xl border border-bord-pr bg-bg-pr p-3">
                    <img v-if="post.preview_url" :src="post.preview_url" alt="" class="size-20 shrink-0 rounded-lg object-cover">
                    <div class="min-w-0 flex-1">
                        <p class="line-clamp-2 text-par-m text-lab-pr">{{ post.caption || post.type }}</p>
                        <p class="mt-2 text-par-s text-lab-sc">{{ post.views }} views · {{ post.engagement }} engagement</p>
                        <p class="mt-1 text-par-s text-lab-sc">{{ post.qualified_views }} qualified views · {{ post.content_type === 'story' ? 'Story' : post.type }}</p>
                        <p class="mt-1 text-par-s text-lab-sc">This month estimate: {{ money(post.estimated_earnings_cents) }}</p>
                    </div>
                    <WalletButton class="self-center" :label="$t('creator.insights')" secondary @click="showInsights(post)" />
                </article>
                <p v-if="!displayedContent.length && !libraryLoading" class="rounded-xl border border-bord-pr bg-bg-pr p-5 text-par-m text-lab-sc">{{ tab === 'home' ? $t('creator.content_empty') : $t('creator.no_content') }}</p>
                <WalletButton v-if="tab === 'content' && libraryHasMore" :label="$t('creator.load_more')" secondary :busy="libraryLoading" @click="loadLibrary(libraryPage + 1)" />
            </section>

            <section v-if="tab === 'community'" class="space-y-3">
                <h2 class="text-title-3 font-semibold">{{ $t('creator.community') }}</h2>
                <article v-for="(comment, index) in community.comments" :key="`comment-${index}`" class="rounded-xl border border-bord-pr bg-bg-pr p-4">
                    <p class="text-par-m font-medium">{{ comment.author || $t('creator.a_viewer') }}</p>
                    <p class="mt-1 text-par-m text-lab-pr2">{{ comment.content }}</p>
                    <RouterLink v-if="comment.post_url" :to="comment.post_url" class="mt-2 block line-clamp-1 text-par-s text-brand-900 hover:underline">{{ $t('creator.on_post', { post: comment.post }) }}</RouterLink>
                    <p v-else class="mt-2 line-clamp-1 text-par-s text-lab-sc">{{ $t('creator.on_post', { post: comment.post }) }}</p>
                </article>
                <p v-if="!community.comments?.length" class="rounded-xl border border-bord-pr bg-bg-pr p-5 text-par-m text-lab-sc">{{ $t('creator.community_empty') }}</p>
                <h3 class="text-par-l font-semibold">{{ $t('creator.new_followers') }}</h3>
                <p v-for="(follower, index) in community.followers" :key="`follower-${index}`" class="rounded-xl border border-bord-pr bg-bg-pr p-3 text-par-m">{{ follower.name || follower.username }}</p>
            </section>

            <section v-if="tab === 'monetize'" class="space-y-4">
                <h2 class="text-title-3 font-semibold">{{ $t('creator.monetize') }}</h2>
                <section class="rounded-xl border border-bord-pr bg-bg-pr p-4">
                    <h3 class="text-par-l font-semibold">{{ $t('creator.payout_account') }}</h3>
                    <p v-if="eligibility.payout_account?.status === 'pending'" class="mt-2 text-par-m text-lab-sc">{{ $t('creator.payout_pending') }}</p>
                    <template v-else-if="eligibility.payout_account?.status === 'verified' && !payoutEditOpen">
                        <p class="mt-2 text-par-m text-lab-sc">{{ $t('creator.payout_verified', { method: eligibility.payout_account.payment_method }) }}</p>
                        <WalletButton class="mt-3" :label="$t('creator.update_payout_account')" secondary @click="payoutEditOpen = true" />
                    </template>
                    <template v-else>
                        <p v-if="eligibility.payout_account?.status === 'rejected'" class="mt-2 text-par-m text-lab-sc">{{ $t('creator.payout_rejected', { reason: eligibility.payout_account.review_reason || $t('creator.payout_rejected_default') }) }}</p>
                        <form v-if="eligibility.payout_methods?.length" class="mt-3 space-y-2" @submit.prevent="savePayoutAccount">
                            <label class="text-par-s text-lab-sc">{{ $t('creator.payout_method') }}
                                <select v-model="payoutMethod" required class="ml-2 min-h-10 rounded-lg border border-bord-pr bg-bg-pr px-3 text-lab-pr">
                                    <option v-for="method in eligibility.payout_methods" :key="method" :value="method">{{ method }}</option>
                                </select>
                            </label>
                            <label class="block text-par-s text-lab-sc">{{ $t('creator.payout_details') }}
                                <textarea v-model.trim="payoutDetails" required minlength="10" maxlength="4000" class="mt-1 min-h-24 w-full rounded-lg border border-bord-pr bg-input-pr px-3 py-2 text-par-m text-lab-pr" :placeholder="$t('creator.payout_details_hint')"></textarea>
                            </label>
                            <p v-if="payoutError" class="text-par-s text-red-600" role="alert">{{ payoutError }}</p>
                            <WalletButton type="submit" :label="payoutSubmitting ? $t('creator.submitting') : $t('creator.submit_payout_account')" :busy="payoutSubmitting" />
                        </form>
                        <p v-else class="mt-2 text-par-s text-lab-sc">{{ $t('creator.payout_methods_unavailable') }}</p>
                    </template>
                </section>
                <div class="grid gap-3 sm:grid-cols-2">
                    <MetricCard :label="$t('creator.qualified_views')" :value="summary.qualified_views" icon="check-verified-02" />
                    <MetricCard :label="$t('creator.this_month_estimate')" :value="money(summary.estimated_earnings_cents)" icon="coins-stacked-01" />
                    <MetricCard :label="$t('creator.wallet_balance')" :value="walletMoney" icon="wallet-02" />
                    <MetricCard :label="$t('creator.settled_earnings')" :value="money(summary.settled_earnings_cents)" icon="credit-card-up" />
                </div>
                <WalletButton :label="$t('creator.open_wallet')" @click="router.push('/wallet')" />
                <WalletButton class="ml-2" :label="$t('creator.withdraw')" secondary @click="openWithdraw" />
                <section v-if="Object.keys(summary.rejection_reasons || {}).length" class="mt-4 rounded-xl border border-bord-pr bg-bg-pr p-4">
                    <h3 class="text-par-l font-semibold">{{ $t('creator.excluded_views') }}</h3>
                    <p v-for="(count, reason) in summary.rejection_reasons" :key="reason" class="mt-2 text-par-s text-lab-sc">{{ reason }} · {{ count }}</p>
                </section>
                <form class="mt-4 space-y-2 rounded-xl border border-bord-pr bg-bg-pr p-4" @submit.prevent="submitAppeal">
                    <h3 class="text-par-l font-semibold">{{ $t('creator.appeal_title') }}</h3>
                    <textarea v-model.trim="appealReason" required minlength="10" maxlength="4000" class="min-h-24 w-full rounded-lg border border-bord-pr bg-input-pr px-3 py-2 text-par-m text-lab-pr" :placeholder="$t('creator.appeal_reason')"></textarea>
                    <WalletButton type="submit" :label="$t('creator.submit_appeal')" :busy="appealSubmitting" />
                    <p v-if="appealMessage" class="text-par-s text-lab-sc" role="status">{{ appealMessage }}</p>
                </form>
            </section>
            </template>
        </template>

        <WalletDialog v-if="insights" :title="$t('creator.post_insights')" icon="bar-chart-12" @close="insights = null">
                <div class="mt-4 flex gap-3">
                    <img v-if="insights.preview_url" :src="insights.preview_url" alt="" class="size-20 rounded-lg object-cover">
                    <div><p class="line-clamp-2 text-par-m">{{ insights.caption || insights.type }}</p><p v-if="insights.published_at" class="mt-1 text-par-s text-lab-sc">{{ new Date(insights.published_at).toLocaleString() }}</p></div>
                </div>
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
                <div v-if="insights.traffic?.length" class="mt-4"><h3 class="text-par-l font-semibold">{{ $t('creator.traffic') }}</h3><p v-for="source in insights.traffic" :key="source.source" class="mt-2 text-par-m text-lab-sc">{{ source.source }} · {{ source.views }} {{ $t('creator.views').toLowerCase() }}</p></div>
                <div v-if="insights.share_sources?.length" class="mt-4"><h3 class="text-par-l font-semibold">{{ $t('creator.share_sources') }}</h3><p v-for="source in insights.share_sources" :key="source.source" class="mt-2 text-par-m text-lab-sc">{{ source.source }} · {{ source.shares }} {{ $t('creator.shares').toLowerCase() }}</p></div>
                <div v-if="insights.audience" class="mt-4 grid grid-cols-2 gap-3">
                    <MetricCard :label="$t('creator.followers_audience')" :value="insights.audience.followers" icon="user-01" />
                    <MetricCard :label="$t('creator.non_followers_audience')" :value="insights.audience.non_followers" icon="users-01" />
                </div>
                <div v-if="insights.video_metrics" class="mt-4 grid grid-cols-2 gap-3">
                    <MetricCard :label="$t('creator.three_second_views')" :value="insights.video_metrics.three_second_views" icon="play" />
                    <MetricCard :label="$t('creator.average_watch_time')" :value="`${insights.video_metrics.average_watch_time_seconds}s`" icon="clock-check" />
                    <MetricCard :label="$t('creator.completions')" :value="insights.video_metrics.completions" icon="check-verified-02" />
                    <MetricCard :label="$t('creator.completion_rate')" :value="`${Math.round(insights.video_metrics.completion_rate * 100)}%`" icon="check-verified-02" />
                </div>
                <div v-if="insights.demographics" class="mt-4"><h3 class="text-par-l font-semibold">{{ $t('creator.demographics') }}</h3><p class="mt-2 text-par-s text-lab-sc">{{ demographicText(insights.demographics) }}</p></div>
                <div class="mt-4"><h3 class="text-par-l font-semibold">{{ $t('creator.reactions') }}</h3><p class="mt-2 text-par-m text-lab-sc">{{ insights.reactions?.map((reaction) => `${reactionEmoji(reaction.id)} ${reaction.count}`).join(' · ') || $t('creator.no_reactions') }}</p></div>
                <p class="mt-4 text-par-s text-lab-sc">{{ $t('creator.qualified_view_note') }}</p>
        </WalletDialog>
    </div>
</template>

<script setup>
import { computed, defineComponent, h, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import ApexCharts from 'apexcharts';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';
import { UIIconsMap } from '@/assets/icons/index.js';
import WalletButton from '@/kernel/vue/components/wallet/WalletButton.vue';
import WalletDialog from '@/kernel/vue/components/wallet/WalletDialog.vue';

defineEmits(['create-post', 'create-story']);

const MetricCard = defineComponent({
    props: { label: String, value: [String, Number], icon: String },
    setup(props) {
        return () => h('article', { class: 'min-w-0 rounded-xl border border-bord-pr bg-bg-pr p-3 sm:p-4' }, [
            h('div', { class: 'flex items-center gap-2 text-par-s text-lab-sc' }, [
                h(SvgIcon, { name: props.icon, type: UIIconsMap.line[props.icon] ? 'line' : 'solid', classes: 'size-4 shrink-0' }),
                h('span', { class: 'min-w-0 wrap-anywhere' }, props.label),
            ]),
            h('p', { class: 'mt-2 wrap-anywhere text-title-3 font-semibold tabular-nums text-lab-pr' }, String(props.value ?? 0)),
        ]);
    },
});

const eligibility = ref({ enabled: false, minimum_followers: 500, followers: 0, can_apply: false, application: null });
const router = useRouter();
const dashboard = ref({ summary: {}, content: [], chart: [], community: { comments: [], followers: [] } });
const days = ref(30);
const tab = ref('home');
const loading = ref(true);
const applying = ref(false);
const payoutSubmitting = ref(false);
const payoutMethod = ref('');
const payoutDetails = ref('');
const payoutError = ref('');
const payoutEditOpen = ref(false);
const appealSubmitting = ref(false);
const appealReason = ref('');
const appealMessage = ref('');
const error = ref('');
const statusError = ref('');
const insights = ref(null);
const chartNode = ref(null);
let apexChart = null;
let apexChartNode = null;
let statusInterval = null;
let statusRefreshPromise = null;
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
const libraryItems = ref([]);
const libraryPage = ref(0);
const libraryHasMore = ref(false);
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
    if(apexChart && apexChartNode !== chartNode.value) {
        apexChart.destroy();
        apexChart = null;
        apexChartNode = null;
    }
    if(! chartNode.value || ! chart.value.length) return;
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
    apexChart = new ApexCharts(chartNode.value, options);
    apexChartNode = chartNode.value;
    await apexChart.render();
};

const loadStatus = async (refreshDashboard = true) => {
    if(statusRefreshPromise) return statusRefreshPromise;

    statusRefreshPromise = (async () => {
        const wasApproved = approved.value;
        const response = await colibriAPI().creator().getFrom('status');
        eligibility.value = response.data.data;
        if(!payoutMethod.value) payoutMethod.value = eligibility.value.payout_methods?.[0] || '';
        statusError.value = '';
        if(approved.value && (refreshDashboard || !wasApproved)) await load(days.value);
    })();

    try {
        await statusRefreshPromise;
    } finally {
        statusRefreshPromise = null;
    }
};

const load = async (range = days.value) => {
    days.value = range;
    try {
        const response = await colibriAPI().creator().params({ days: range }).getFrom('dashboard');
        dashboard.value = response.data.data;
        renderChart();
    } catch {
        error.value = __t('creator.dashboard_load_failed');
    }
};

const loadLibrary = async (page = 1) => {
    libraryLoading.value = true;
    libraryError.value = '';
    try {
        const response = await colibriAPI().creator().params({ days: days.value, type: contentFilter.value, sort: contentSort.value, page }).getFrom('content');
        const result = response.data.data;
        libraryItems.value = page === 1 ? result.items : [...libraryItems.value, ...result.items];
        libraryPage.value = page;
        libraryHasMore.value = result.has_more;
    } catch {
        libraryError.value = __t('creator.content_load_failed');
    } finally {
        libraryLoading.value = false;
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
    loading.value = true;
    statusError.value = '';
    try {
        await loadStatus();
    } catch (requestError) {
        statusError.value = requestError?.response?.data?.message || __t('creator.status_load_failed');
    } finally {
        loading.value = false;
    }
};

const refreshStatusAfterFollowChange = () => loadStatus(false).catch(() => {});

const submitAppeal = async () => {
    appealSubmitting.value = true;
    appealMessage.value = '';
    try {
        await colibriAPI().creator().with({ reason: appealReason.value }).sendTo('appeals');
        appealReason.value = '';
        appealMessage.value = __t('creator.appeal_submitted');
    } catch (requestError) {
        error.value = requestError?.response?.data?.message || __t('creator.application_failed');
    } finally {
        appealSubmitting.value = false;
    }
};

const showInsights = async (post) => {
    try {
        const endpoint = post.content_type === 'story' ? `stories/${post.id}/insights` : `posts/${post.id}/insights`;
        const response = await colibriAPI().creator().params({ days: days.value }).getFrom(endpoint);
        insights.value = response.data.data;
    } catch {
        error.value = __t('creator.insights_load_failed');
    }
};

const money = (cents = 0) => `${summary.value.wallet_currency || ''} ${(Number(cents || 0) / 100).toFixed(2)}`.trim();

onMounted(async () => {
    try {
        await loadStatus();
    } catch (requestError) {
        statusError.value = requestError?.response?.data?.message || __t('creator.status_load_failed');
    } finally {
        loading.value = false;
        window.addEventListener('zulors:follow-state-changed', refreshStatusAfterFollowChange);
        statusInterval = window.setInterval(() => {
            if(document.visibilityState === 'visible') refreshStatusAfterFollowChange();
        }, 30000);
    }
});

watch([tab, loading], () => renderChart());
watch([tab, contentFilter, contentSort, days], () => {
    if(tab.value === 'content') loadLibrary(1);
});
watch(chart, () => renderChart(), { deep: true });
onUnmounted(() => {
    window.removeEventListener('zulors:follow-state-changed', refreshStatusAfterFollowChange);
    if(statusInterval) window.clearInterval(statusInterval);
    apexChart?.destroy();
    apexChart = null;
});
</script>
