<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReportCampaignRelevance extends Command
{
    protected $signature = 'ads:report-relevance {--days=7}';

    protected $description = 'Compare staging ad delivery and ranking latency by pilot arm and placement';

    public function handle(): int
    {
        $days = min(14, max(1, (int) $this->option('days')));
        $since = now()->subDays($days);
        $delivery = DB::table('ad_deliveries')->where('served_at', '>=', $since)
            ->whereIn('relevance_arm', ['pilot', 'control']);
        $clickCharges = DB::table('ad_events')->where('event_type', 'cta_click')->where('charged_cents', '>', 0)
            ->where('created_at', '>=', $since)->groupBy('delivery_id')->selectRaw('delivery_id, SUM(charged_cents) AS cents');
        $rows = (clone $delivery)->leftJoinSub($clickCharges, 'click_charges', 'click_charges.delivery_id', '=', 'ad_deliveries.delivery_id')
            ->selectRaw('relevance_arm, placement, COUNT(*) AS served, COUNT(viewable_at) AS qualified,
                COUNT(DISTINCT CASE WHEN viewable_at IS NOT NULL THEN user_id END) AS people,
                COUNT(negative_feedback_at) AS negative, COALESCE(SUM(ad_deliveries.charged_cents), 0) AS view_cents,
                COALESCE(SUM(click_charges.cents), 0) AS click_cents')
            ->groupBy('relevance_arm', 'placement')->get()->keyBy(fn ($row) => $row->relevance_arm.'|'.$row->placement);
        $latency = $this->rankerLogs($since);
        $this->table(['Arm', 'Placement', 'Eligible slots', 'Served', 'Qualified', 'Reach', 'Hide/report', 'View cents', 'Click cents', 'p95 ms'],
            $rows->keys()->merge(array_keys($latency))->unique()->sort()->map(function ($key) use ($rows, $latency) {
                [$arm, $placement] = explode('|', $key, 2);
                $row = $rows->get($key);
                $samples = $latency[$key] ?? [];
                $eligibleSlots = count(array_filter($samples, fn ($sample) => $sample['eligible']));
                $times = array_column($samples, 'ms');
                sort($times, SORT_NUMERIC);
                return [$arm, $placement, $eligibleSlots, $row?->served ?? 0, $row?->qualified ?? 0, $row?->people ?? 0,
                    $row?->negative ?? 0, $row?->view_cents ?? 0, $row?->click_cents ?? 0,
                    $times ? $times[(int) ceil(count($times) * .95) - 1] : '—'];
            }));
        $this->reportOutcomes(clone $delivery, $since);
        $this->table(['Arm', 'Placement', 'Client', 'Account cohort at serve', 'Served', 'Qualified', 'Reach'],
            $delivery->selectRaw('relevance_arm, placement, delivery_client, account_cohort,
                COUNT(*) AS served, COUNT(viewable_at) AS qualified,
                COUNT(DISTINCT CASE WHEN viewable_at IS NOT NULL THEN user_id END) AS people')
                ->groupBy('relevance_arm', 'placement', 'delivery_client', 'account_cohort')->get()
                ->map(fn ($row) => array_values((array) $row)));
        $this->line('Use the spend audit for charge reconciliation.');

        return self::SUCCESS;
    }

    private function reportOutcomes(\Illuminate\Database\Query\Builder $delivery, \Carbon\CarbonInterface $since): void
    {
        $events = DB::table('ad_events')->where('created_at', '>=', $since)->groupBy('delivery_id')
            ->selectRaw("delivery_id,
                MAX(CASE WHEN event_type = 'cta_click' AND verified_cta THEN 1 ELSE 0 END) AS clicked,
                MAX(CASE WHEN event_type = 'landing_visit' THEN 1 ELSE 0 END) AS landed,
                MAX(CASE WHEN event_type = 'lead' THEN 1 ELSE 0 END) AS led");
        $messages = DB::table('ad_messenger_attributions as attribution')
            ->join('messages', 'messages.id', '=', 'attribution.first_message_id')
            ->where('messages.created_at', '>=', $since)->select('attribution.delivery_id')->distinct();
        $rows = $delivery->whereNotNull('viewable_at')
            ->join('ads', 'ads.id', '=', 'ad_deliveries.ad_id')
            ->leftJoinSub($events, 'events', 'events.delivery_id', '=', 'ad_deliveries.delivery_id')
            ->leftJoinSub($messages, 'first_messages', 'first_messages.delivery_id', '=', 'ad_deliveries.delivery_id')
            ->selectRaw("relevance_arm, placement, COUNT(CASE WHEN objective = 'awareness' THEN 1 END) AS awareness_views,
                COUNT(DISTINCT CASE WHEN objective = 'awareness' THEN ad_deliveries.user_id END) AS awareness_reach,
                COUNT(CASE WHEN objective = 'traffic' AND promoted_product_id IS NULL AND events.clicked = 1 THEN 1 END) AS traffic_clicks,
                COUNT(CASE WHEN objective = 'traffic' AND promoted_product_id IS NOT NULL AND events.landed = 1 THEN 1 END) AS product_visits,
                COUNT(CASE WHEN objective = 'message' AND first_messages.delivery_id IS NOT NULL THEN 1 END) AS first_messages,
                COUNT(CASE WHEN objective = 'lead' AND events.led = 1 THEN 1 END) AS leads")
            ->groupBy('relevance_arm', 'placement')->get();
        $this->table(['Arm', 'Placement', 'Awareness views', 'Awareness reach', 'Traffic clicks', 'Product visits', 'First messages', 'Leads'],
            $rows->map(fn ($row) => array_values((array) $row)));
    }

    private function rankerLogs(\Carbon\CarbonInterface $since): array
    {
        $samples = [];
        foreach (glob(storage_path('logs/ad-delivery-*.log')) ?: [] as $path) {
            if (strcmp(substr($path, -14, 10), $since->toDateString()) < 0) continue;
            foreach (new \SplFileObject($path) as $line) {
                if (! preg_match('/^\[([^\]]+)\].*ads\.delivery\.(selected|empty) (\{.*\})\s*$/', $line, $matches)
                    || strcmp($matches[1], $since->toDateTimeString()) < 0) continue;
                $entry = json_decode($matches[3], true);
                if (! in_array($entry['relevance_arm'] ?? null, ['pilot', 'control'], true)
                    || ! isset($entry['placement'], $entry['selection_ms'])) continue;
                $samples[$entry['relevance_arm'].'|'.$entry['placement']][] = [
                    'eligible' => $matches[2] === 'selected', 'ms' => (float) $entry['selection_ms'],
                ];
            }
        }

        return $samples;
    }
}
