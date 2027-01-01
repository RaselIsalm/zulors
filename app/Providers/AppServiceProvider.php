<?php

namespace App\Providers;

use App\Data\DataCapsule;
use App\Mail\Transport\BrevoApiTransport;
use App\Models\Post;
use App\Observers\PostAutoTestReactionObserver;
use App\Services\Filesystem\RoundRobin\RoundRobinService;
use App\Support\Languages;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Opcodes\LogViewer\Facades\LogViewer;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(RoundRobinService::class, function () {
            return new RoundRobinService();
        });

        $this->app->singleton(DataCapsule::class, function () {
            return new DataCapsule();
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        bcscale(2);

        \Illuminate\Support\Facades\RateLimiter::for('binance-claims', fn ($request) =>
            \Illuminate\Cache\RateLimiting\Limit::perMinute(10)->by('binance-claims:'.$request->user()->id));
        \Illuminate\Support\Facades\RateLimiter::for('binance-status', fn ($request) =>
            \Illuminate\Cache\RateLimiting\Limit::perMinute(120)->by('binance-status:'.$request->user()->id));
        \Illuminate\Support\Facades\RateLimiter::for('binance-reviews', fn ($request) =>
            \Illuminate\Cache\RateLimiting\Limit::perMinute(20)->by('binance-reviews:'.$request->user()->id));

        \Illuminate\Support\Facades\RateLimiter::for('virtual-card-reveal', fn ($request) =>
            \Illuminate\Cache\RateLimiting\Limit::perMinute($request->boolean('prefetch') ? 4 : 12)
                ->by('virtual-card-'.($request->boolean('prefetch') ? 'prefetch:' : 'reveal:').$request->user()->id));

        Post::observe(PostAutoTestReactionObserver::class);
        \App\Models\Reaction::observe(\App\Observers\PostReactionMembershipObserver::class);

        foreach ([
            \App\Events\User\Chat\MessageReceivedEvent::class,
            \App\Events\User\Chat\MessageMediaReadyEvent::class,
            \App\Events\User\Chat\MessageReactionsUpdatedEvent::class,
            \App\Events\User\Chat\MessageReadEvent::class,
            \App\Events\User\Chat\MessageDeliveredEvent::class,
            \App\Events\User\Chat\MessageDeletedEvent::class,
        ] as $eventClass) {
            \Illuminate\Support\Facades\Event::listen($eventClass, function ($event): void {
                app(\App\Services\Chat\ChatChangeJournal::class)->capture($event);
            });
        }

        Mail::extend('brevo_api', function (array $config) {
            return new BrevoApiTransport(
                (string) ($config['key'] ?? ''),
                (int) ($config['timeout'] ?? 60)
            );
        });

        View::composer('layouts.spa.apps.parts.embeds', function ($view) {
            $view->with('localeName', (new Languages())->getLocaleName());
        });

        View::composer(['adminLayout::index', 'authLayout::index', 'layouts.spa.apps.parts.pwa', 'layouts.spa.apps.parts.boot-shell-hints'], function ($view) {
            $view->with('buildNumber', cache()->rememberForever('frontend_build_number', function() {
                $buildNumberPath = storage_path('frontend/build.num');

                if(is_file($buildNumberPath)) {
                    $buildNumber = trim((string) file_get_contents($buildNumberPath));

                    if($buildNumber !== '') {
                        return $buildNumber;
                    }
                }

                return (string) random_int(1, 1000000);
            }));
        });

        LogViewer::auth(function() {
            return auth_check() && me()->isRoot();
        });

        $livewireComponents = [
            'admin.config.pwa' => \App\Livewire\Admin\Config\PWA::class,
            'admin.config.ffmpeg' => \App\Livewire\Admin\Config\FFMPeg::class,
            'admin.config.ffmpeg-test' => \App\Livewire\Admin\Config\FFMPegTest::class,
        ];

        foreach ($livewireComponents as $alias => $class) {
            Livewire::component($alias, $class);
        }
    }
}
