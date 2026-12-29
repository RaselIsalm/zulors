<?php
use App\Jobs\Payment\ProcessStripeWebhookEvent;
/*
|--------------------------------------------------------------------------
| Zulors - The Ultimate Zulors Web Application.
|--------------------------------------------------------------------------
| Author: Mansur Terla. Full-Stack Web Developer, UI/UX Designer.
| Website: www.terla.me
| E-mail: mansurtl.contact@gmail.com
| Instagram: @mansur_terla
| Telegram: @mansurtl_contact
|--------------------------------------------------------------------------
| Copyright (c)  Zulors. All rights reserved.
|--------------------------------------------------------------------------
*/

use App\Info\Zulors;
use App\Enums\Post\AutoTestReactionStatus;
use App\Jobs\User\Timeline\ApplyStagingPostTestReactions;
use App\Jobs\User\Timeline\PublishAutoTestReactions;
use App\Models\Post;
use App\Models\PostTestReactionRequest;
use App\Services\TestContent\StagingPostTestReactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Services\Timeline\ReelQualityService;
use App\Services\Ad\AdRewardService;
use App\Services\Timeline\UserInterestService;
use App\Services\Timeline\CreatorQualityService;

/*
|--------------------------------------------------------------------------
| Story Clear Command
|--------------------------------------------------------------------------
| This command clears expired stories from the database every hour.
|--------------------------------------------------------------------------
*/

Schedule::command('story:clear')->hourly();
Schedule::command('creator:settle-earnings')->dailyAt('01:00')->withoutOverlapping();
Schedule::call(fn () => \Illuminate\Support\Facades\DB::table('creator_story_view_sessions')
    ->where('started_at', '<', now()->subDay())->delete())
    ->name('creator-story-session-cleanup')->dailyAt('03:20')->withoutOverlapping();

Schedule::call(function () {
    \App\Models\Ad::query()->campaigns()->where('draft_deleted_at', '<=', now()->subDays(7))
        ->select(['id', 'user_id'])->eachById(fn ($draft) =>
            app(\App\Services\Ad\CampaignDrafts::class)->delete($draft->user_id, $draft->id, expiredOnly: true));
})->name('campaign-draft-trash')->daily()->withoutOverlapping();

Schedule::command('chat:invite-clear')->weekly();

Schedule::command('interests:decay')->dailyAt('02:30');
Schedule::command('timeline:affinity-decay')->dailyAt('02:35');
Schedule::command('feed:prune-seen --apply')->dailyAt('02:45')->withoutOverlapping();
Schedule::command('timeline:creator-quality-daily')->dailyAt('03:15');
Schedule::command('timeline:reel-quality-hourly')->hourlyAt(20);

Schedule::command('media:cleanup-temp --hours=72')->dailyAt('03:00')->withoutOverlapping();
Schedule::call(fn () => app(\App\Services\Marketplace\MarketplaceImageService::class)->expire())
    ->name('marketplace-image-editor-cleanup')->daily()->withoutOverlapping();
Schedule::command('story-music:expire-original-audio --delete-files')->hourly()->withoutOverlapping();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
Schedule::call(function () {
    \App\Models\EventIngest::query()
        ->where(function ($query): void {
            $query->where(function ($pending): void {
                $pending->where('status', 'pending')->where('updated_at', '<=', now()->subMinute());
            })->orWhere(function ($processing): void {
                $processing->where('status', 'processing')->where('updated_at', '<=', now()->subMinutes(10));
            });
        })
        ->orderBy('id')
        ->limit(100)
        ->get()
        ->each(function (\App\Models\EventIngest $ingest): void {
            $ingest->forceFill(['status' => 'pending'])->save();
            \App\Jobs\Events\ProcessEventIngest::dispatch($ingest->id);
            $ingest->touch();
        });
})->name('event-ingest-recovery')->everyMinute()->withoutOverlapping();
Schedule::command('media:reconcile-publications')->everyFiveMinutes()->withoutOverlapping();
Schedule::call(function (): void {
    $postIds = Post::query()->pendingAutoTestReactions()
        ->where('updated_at', '<=', now()->subMinutes(5))
        ->orderBy('id')->limit(100)->pluck('id');

    foreach ($postIds as $postId) {
        PublishAutoTestReactions::dispatch($postId);
    }
})->name('auto-test-reaction-recovery')->everyFiveMinutes()->withoutOverlapping()
    ->skip(fn () => app()->environment('staging'));
Schedule::call(function (): void {
    $requests = PostTestReactionRequest::query()
        ->where('status', AutoTestReactionStatus::PENDING)
        ->where('updated_at', '<=', now()->subMinutes(5))
        ->orderBy('updated_at')->orderBy('post_id')->limit(100)->get(['post_id', 'attempt']);

    foreach ($requests as $request) {
        ApplyStagingPostTestReactions::dispatchRequest($request->post_id, $request->attempt);
    }
})->name('staging-post-test-reaction-recovery')->everyFiveMinutes()->withoutOverlapping()
    ->when(fn () => StagingPostTestReactions::enabled());
Schedule::command('media:reconcile-reel-hls'.(config('media.stories_hls.enabled') ? ' --include-stories' : ''))
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('calls:cleanup-stale --limit=200')->everyMinute()->withoutOverlapping();
Schedule::command('ads:reset-monthly-credits')->dailyAt('00:10')->withoutOverlapping();
Schedule::command('ads:prune-delivery-data')->dailyAt('03:45')->withoutOverlapping();

Artisan::command('app:version', function () {
    $this->info(Zulors::VERSION);
});

Artisan::command('db:test', function () {
    try {
        DB::connection()->getPdo();

        $this->info('OK. Your app is connected to database: ' . DB::connection()->getDatabaseName());
    } catch (Exception $e) {
        $this->error('Could not connect to the database: ' . $e->getMessage());
    }
});

Artisan::command('marketplace:backfill-locations {--apply : Save high-confidence address matches}', function () {
    $aliases = [
        'BD2015' => ['chittagong', 'chattagram', 'চিটাগাং', 'চট্টগ্রাম'],
        'BD2030' => ['cox bazar', "cox's bazar", 'কক্সবাজার'],
        'BD3026' => ['dhaka', 'ঢাকা'],
    ];
    $districts = \App\Models\MarketplaceLocation::query()->where('type', 'district')->get();
    $matched = 0;
    $ambiguous = 0;
    $unmatched = 0;

    \App\Models\Product::query()->whereNotNull('address')->whereNull('district_code')
        ->where('status', '!=', \App\Enums\Product\ProductStatus::DRAFT->value)
        ->orderBy('id')->chunkById(200, function ($products) use ($districts, $aliases, &$matched, &$ambiguous, &$unmatched) {
            foreach ($products as $product) {
                $originalAddress = (string) $product->address;
                $address = mb_strtolower($originalAddress);
                $candidates = $districts->filter(function ($district) use ($address, $aliases) {
                    $names = [$district->name_en, $district->name_bn, ...($aliases[$district->code] ?? [])];
                    return collect($names)->contains(fn ($name) => $name !== '' && str_contains($address, mb_strtolower($name)));
                })->values();

                if ($candidates->count() !== 1) {
                    $candidates->isEmpty() ? $unmatched++ : $ambiguous++;
                    continue;
                }

                $district = $candidates->first();
                $division = \App\Models\MarketplaceLocation::query()->whereKey($district->parent_code)->first();
                $namesToRemove = [
                    $district->name_en,
                    $district->name_bn,
                    $division?->name_en,
                    $division?->name_bn,
                    'Bangladesh',
                    'বাংলাদেশ',
                    ...($aliases[$district->code] ?? []),
                ];
                $upazilas = \App\Models\MarketplaceLocation::query()->where('type', 'upazila')->where('parent_code', $district->code)->get();
                $upazila = $upazilas->first(fn ($location) => str_contains($address, mb_strtolower($location->name_en))
                    || str_contains($address, mb_strtolower($location->name_bn)));

                if ($upazila) {
                    $namesToRemove[] = $upazila->name_en;
                    $namesToRemove[] = $upazila->name_bn;
                }

                $area = trim(preg_replace('/[\\s,;|]+/u', ' ', preg_replace(
                    '/'.implode('|', array_map(fn ($name) => preg_quote(mb_strtolower($name), '/'), array_filter($namesToRemove))).'/iu',
                    ' ',
                    $originalAddress,
                ) ?? ''), " \t\n\r\0\x0B,-|");
                $matched++;

                if ($this->option('apply')) {
                    $product->update([
                        'division_code' => $division?->code,
                        'district_code' => $district->code,
                        'upazila_code' => $upazila?->code,
                        'area' => $area !== '' ? $area : null,
                        'area_normalized' => \App\Services\Marketplace\MarketplaceLocationService::normalize($area),
                    ]);
                }
            }
        });

    $this->info(($this->option('apply') ? 'Updated' : 'Would update')." {$matched} listings.");
    $this->line("Ambiguous: {$ambiguous}. Unmatched: {$unmatched}.");
    if (! $this->option('apply')) {
        $this->comment('Run again with --apply to save these high-confidence matches.');
    }
})->purpose('Preview or apply safe location matches for existing marketplace addresses');

Artisan::command('interests:decay', function () {
    $updatedCount = app(UserInterestService::class)->decayAll();

    $this->info("Decayed {$updatedCount} user interest scores.");
});

Artisan::command('timeline:affinity-decay', function () {
    $updatedCount = app(UserInterestService::class)->decayAll();

    $this->info("Decayed {$updatedCount} timeline affinity scores.");
});

Artisan::command('timeline:creator-quality-daily', function () {
    $warmedCount = app(CreatorQualityService::class)->warmRecent();

    $this->info("Warmed {$warmedCount} creator quality scores.");
});

Artisan::command('timeline:reel-quality-hourly', function () {
    $warmedCount = app(ReelQualityService::class)->warmRecent();

    $this->info("Warmed {$warmedCount} reel quality scores.");
});

Artisan::command('events:replay-dead-letter {id?}', function (?int $id = null) {
    $query = \App\Models\EventDeadLetter::query()->whereNull('replayed_at')->orderBy('id');
    if ($id) {
        $query->whereKey($id);
    }

    $replayed = 0;
    $query->limit($id ? 1 : 100)->get()->each(function (\App\Models\EventDeadLetter $deadLetter) use (&$replayed): void {
        $ingest = $deadLetter->ingest;
        if (! $ingest) {
            return;
        }

        $ingest->forceFill([
            'status' => 'pending',
            'attempts' => 0,
            'last_error' => null,
            'next_attempt_at' => now(),
        ])->save();
        $deadLetter->forceFill(['replayed_at' => now()])->save();
        \App\Jobs\Events\ProcessEventIngest::dispatch($ingest->id);
        $replayed++;
    });

    $this->info("Replayed {$replayed} event(s).");
})->purpose('Replay events from the dead-letter queue');

Artisan::command('events:health', function () {
    $latencies = \App\Models\EventIngest::query()
        ->whereNotNull('processed_at')
        ->where('processed_at', '>=', now()->subDay())
        ->get(['created_at', 'processed_at'])
        ->map(fn (\App\Models\EventIngest $event): int => (int) \Carbon\Carbon::parse($event->created_at)
            ->diffInMilliseconds(\Carbon\Carbon::parse($event->processed_at)))
        ->sort()
        ->values();
    $percentile = static function ($values, float $percent): int {
        if ($values->isEmpty()) {
            return 0;
        }

        $index = max(0, (int) ceil($values->count() * $percent) - 1);

        return (int) $values->get($index, 0);
    };

    $this->table(['Metric', 'Value'], [
        ['pending', \App\Models\EventIngest::query()->where('status', 'pending')->count()],
        ['dead_letters_24h', \App\Models\EventDeadLetter::query()->where('created_at', '>=', now()->subDay())->count()],
        ['accepted_1h', \App\Models\EventIngest::query()->where('created_at', '>=', now()->subHour())->count()],
        ['processed_1h', \App\Models\EventIngest::query()->where('status', 'processed')->where('processed_at', '>=', now()->subHour())->count()],
        ['processing_latency_p95_ms_24h', $percentile($latencies, 0.95)],
        ['processing_latency_p99_ms_24h', $percentile($latencies, 0.99)],
        ['oldest_pending_seconds', (int) (\App\Models\EventIngest::query()->where('status', 'pending')->min('created_at') ? now()->diffInSeconds(\Carbon\Carbon::parse(\App\Models\EventIngest::query()->where('status', 'pending')->min('created_at'))) : 0)],
    ]);
})->purpose('Show event ingestion and dead-letter queue health');

Artisan::command('ads:reset-monthly-credits', function () {
    $resetDay = (int) config('wallet.ads_reward.reset_day', 1);

    if((int) now()->day !== $resetDay) {
        $this->info('Skipped. Today is not the configured ads reward reset day.');

        return;
    }

    $processed = app(AdRewardService::class)->resetMonthlyCredits();

    $this->info("Reset monthly ads rewards for {$processed} verified users.");
});

Artisan::command('ads:grant-current-month-credits', function () {
    $stats = app(AdRewardService::class)->grantCurrentMonthToEligibleUsers();

    $this->info(sprintf(
        'Granted current-month ads rewards to %d verified users. Already granted: %d. Eligible checked: %d.',
        $stats['granted'],
        $stats['already_granted'],
        $stats['eligible']
    ));
});

Artisan::command('ads:prune-delivery-data', function () {
    $cutoff = now()->subDays((int) config('ads.personalization.event_retention_days', 90));
    $scrubbedEvents = \App\Models\AdEvent::query()->where('created_at', '<', $cutoff)
        ->where(function($query) {
            $query->whereNotNull('user_id')->orWhereNotNull('delivery_id')->orWhereNotNull('session_id');
        })->update(['user_id' => null, 'delivery_id' => null, 'session_id' => null]);
    if (\Illuminate\Support\Facades\Schema::hasTable('ad_delivery_measurements')) {
        DB::table('ad_delivery_measurements')->where('observed_at','<',$cutoff)->delete();
        DB::table('ad_selection_receipts')->where('created_at','<',$cutoff)->delete();
    }
    $deletedDeliveries = \App\Models\AdDelivery::query()->where('served_at', '<', $cutoff)->delete();
    DB::table('ad_relevance_signals')->where('occurred_at', '<', now()->subDays(90))
        ->orWhere(fn ($query) => $query->where('action', 'search')->where('occurred_at', '<', now()->subDays(7)))
        ->delete();

    $this->info("Scrubbed {$scrubbedEvents} old event identities and removed {$deletedDeliveries} delivery records.");
});

Schedule::call(fn () => app(\App\Services\Ad\BangladeshAdRenewal::class)->runDue())
    ->name('prepare-bangladesh-ad-renewals')->everyMinute()->withoutOverlapping(2);

Schedule::call(fn () => app(\App\Services\Ad\BangladeshAdBudget::class)->completeExpired())
    ->name('complete-expired-bangladesh-ads')->everyMinute()->withoutOverlapping(2);

Schedule::call(fn () => app(\App\Services\Ad\CampaignLifecycle::class)->reconcile())
    ->name('reconcile-campaign-status')->everyMinute()->withoutOverlapping(2);

Schedule::command('ads:audit-fixed-view-spend')->hourly()->withoutOverlapping();

Artisan::command('ads:index-relevance-topics', function () {
    $ranker = app(\App\Services\Ad\CampaignRelevanceRanker::class);
    \App\Models\Ad::query()->approved()->eachById(fn ($ad) => $ranker->index($ad));
    $this->info('Indexed approved campaign relevance topics.');
});

Schedule::call(function () {
    \App\Models\Payment::query()->where('status', \App\Enums\Payment\PaymentStatus::COMPLETED)
        ->where('payment_type', \App\Enums\Payment\PaymentType::DEPOSIT)
        ->where('updated_at', '>=', now()->subDays(7))
        ->where('metadata->campaign_funds_check', 'pending')->orderBy('id')->limit(100)->pluck('id')
        ->each(fn ($id) => \App\Jobs\Ad\NotifyCampaignFundsAvailable::dispatch($id));
})->name('recover-campaign-funding-notifications')->everyFiveMinutes()->withoutOverlapping();

Schedule::call(function () {
    DB::table('payment_webhook_events')
        ->where('provider', 'stripe')->where('attempts', '<', 8)
        ->where(function ($query): void {
            $query->where(function ($queued): void {
                $queued->whereIn('status', ['queued', 'retry'])->where('updated_at', '<=', now()->subMinutes(5));
            })->orWhere(function ($processing): void {
                $processing->where('status', 'processing')->where('updated_at', '<=', now()->subMinutes(10));
            });
        })
        ->orderBy('id')->limit(100)->pluck('provider_event_id')
        ->each(fn ($eventId) => ProcessStripeWebhookEvent::dispatch($eventId));
})->name('payment-webhook-recovery')->everyFiveMinutes()->withoutOverlapping();
if (\App\Settings\Acquiring\NowPaymentsSettings::available()) {
    Schedule::call(function () {
        if (! app(\App\Settings\Acquiring\NowPaymentsSettings::class)->configured()) return;

        $checkout = app(\App\Services\Payment\NowPayments\NowPaymentsCheckout::class);
        $driver = app(\App\Services\Payment\Drivers\NowPaymentsDriver::class);
        \App\Models\Payment::query()->where('payment_method', 'nowpayments')
            ->where('status', \App\Enums\Payment\PaymentStatus::PENDING->value)
            ->where('updated_at', '<=', now()->subMinutes(5))
            ->where('created_at', '>=', now()->subDays(7))
            ->whereNotNull('metadata->nowpayments->payment_id')
            ->oldest('updated_at')->limit(10)->get()
            ->each(function ($payment) use ($checkout, $driver) {
                $checkout->reconcile($payment, $driver);
                $payment->touch();
            });
    })->name('reconcile-nowpayments-pending')->everyFiveMinutes()->withoutOverlapping(5);
}

Schedule::command('payments:reconcile-stripe-pending')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::call(function (): void {
    \App\Models\ChatChange::whereNull('dispatched_at')->where('created_at', '<=', now()->subMinute())
        ->oldest('id')->limit(200)->pluck('id')
        ->each(fn ($id) => \App\Jobs\User\Chat\DeliverChatChange::dispatch($id)->onQueue('high'));
})->name('messenger-change-recovery')->everyMinute()->withoutOverlapping();

Schedule::call(function (): void {
    \App\Models\Media::where('mediaable_type', \App\Models\Message::class)
        ->whereIn('metadata->chat_compatibility->state', ['queued', 'retry', 'processing'])
        ->where('updated_at', '<', now()->subMinutes(25))->oldest('id')->limit(50)->pluck('id')
        ->each(fn ($id) => \App\Jobs\User\Chat\PrepareChatPlayback::dispatch($id));
})->name('messenger-playback-recovery')->everyFiveMinutes()->withoutOverlapping();

Schedule::call(function (): void {
    if (! config('post_engagement.mutations')) return;
    DB::table('post_campaign_outbox')->whereNull('processed_at')->where('attempts', '<', 8)
        ->where('next_attempt_at', '<=', now())->orderBy('id')->limit(100)->pluck('id')
        ->each(fn ($id) => \App\Jobs\Ad\ProcessPostCampaignAttribution::dispatch($id));
})->name('post-campaign-attribution-recovery')->everyMinute()->withoutOverlapping();

Schedule::call(function (): void {
    if (! config('post_engagement.mutations')) return;
    $count = DB::table('post_campaign_outbox')->whereNull('processed_at')->where('created_at', '<', now()->subMinutes(15))->count();
    if ($count) logger()->warning('campaign.attribution.backlog', ['count' => $count]);
})->name('post-engagement-health')->everyFifteenMinutes()->withoutOverlapping();

Artisan::command('binance:bind-sender {uuid} {owner} {reviewer} {sender} {evidence}', function () {
    app(\App\Services\Payment\Binance\BinanceReconciler::class)->bind(
        $this->argument('uuid'), (int) $this->argument('owner'),
        \App\Models\User::findOrFail($this->argument('reviewer')),
        $this->argument('sender'), $this->argument('evidence')
    );
    $this->info('Sender bound to pending order.');
})->purpose('Bind an independently verified personal BSC sender before transfer');

Artisan::command('binance:reconcile {--inspect}', function () {
    $service = app(\App\Services\Payment\Binance\BinanceReconciler::class);
    $directory = dirname(base_path(), 2).'/email/zulors.com/binance-deposits-testing/.maildir';
    $signals = 0;
    foreach (['new', 'cur'] as $folder) {
        if (!is_readable("$directory/$folder")) {
            $this->warn("Mailbox folder unavailable: $folder");
            continue;
        }
        foreach (new DirectoryIterator("$directory/$folder") as $file) {
            if (!$file->isFile() || $file->isLink() || $file->getSize() > 524288
                || $file->getMTime() < time() - 86400) continue;
            if ($service->mailHint((string) file_get_contents($file->getPathname()))) $signals++;
        }
    }
    $this->info("Recent USDT mail signals: $signals");
    if ($this->option('inspect')) return;
    // Mail only accelerates retries. Reconcile independently if delivery is delayed.
    $orders = DB::table('binance_sender_bindings as b')->join('binance_deposits as d', 'd.id', '=', 'b.deposit_id')
        ->where('d.state', 'under_review')->where('d.submitted_at', '>=', now()->subDay())
        ->where(fn ($q) => $q->whereNull('b.checked_at')->orWhere('b.checked_at', '<', now()->subMinutes($signals ? 1 : 5)))
        ->orderByRaw('CASE WHEN b.checked_at IS NULL THEN 0 ELSE 1 END')->orderBy('b.checked_at')
        ->limit(5)->pluck('b.deposit_id');
    foreach ($orders as $id) {
        DB::table('binance_sender_bindings')->where('deposit_id', $id)->update(['checked_at' => now()]);
        try {
            $service->reconcile(\App\Models\BinanceDeposit::findOrFail($id));
        } catch (Throwable $e) {
            report($e);
            $this->error("Deposit $id remains subject to review.");
        }
    }
})->purpose('Check finalized BSC transfers for pre-bound orders');

if (app()->environment('staging') && config('app.url') === 'https://testing.zulors.com') {
    Schedule::command('binance:reconcile')->everyMinute()->withoutOverlapping(10)->runInBackground();
}

if (app()->environment('staging') && config('app.url') === 'https://testing.zulors.com' && config('binance.mail_checkout')) {
    Schedule::call(static function (): void {
        static $inbox;
        ($inbox ??= app(\App\Services\Payment\Binance\BinanceMailInbox::class))->scan();
    })->name('binance-mail-inbox')->everySecond()->withoutOverlapping(1);
}

if (app()->environment('staging') && config('app.url') === 'https://testing.zulors.com') {
    // Finish accepted receipts even if checkout intake is turned off during a rollout.
    Schedule::call(function (): void {
        $service = app(\App\Services\Payment\Binance\BinanceDepositService::class);
        $ids = \App\Models\BinanceDeposit::where('state', 'processing')->where('credit_after', '<=', now())
            ->orderBy('credit_after')->limit(10)->pluck('id');
        foreach ($ids as $id) {
            try {
                $service->finalizeInternal($id);
            } catch (Throwable $error) {
                report($error);
                \App\Models\BinanceDeposit::whereKey($id)->where('state', 'processing')
                    ->update(['credit_after' => now()->addMinute()]);
            }
        }
    })->name('binance-finalize-internal')->everySecond()->withoutOverlapping(1);
}

if (\App\Settings\VirtualCardSettings::available()) {
    Schedule::command('virtual-cards:reconcile')->everyTenMinutes()->withoutOverlapping();
}
