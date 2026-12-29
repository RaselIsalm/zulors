<?php

namespace App\Support\Bootstrap;

use App\Services\Features\FeatureRolloutService;
use App\Support\Languages;

final class RuntimeEmbeds
{
    public function toArray(): array
    {
        $path = base_path('lang/'.app()->getLocale().'/api/index.php');
        $messages = require (is_file($path) ? $path : base_path('lang/en/api/index.php'));
        $messages['virtual_cards'] = trans('virtual_cards');
        $features = config('features');
        foreach (['reels_smooth_playback', 'reels_home_handoff', 'reels_compact_feed', 'home_feed_startup_v1'] as $name) {
            $features[$name]['enabled'] = app(FeatureRolloutService::class)->enabled($name);
        }
        $routes = [];
        foreach ([
            'business_dashboard_index'=>'business.dashboard.index', 'business_ads_index'=>'business.ads.index',
            'business_ads_create'=>'business.ads.create', 'business_market_index'=>'business.market.index',
            'business_market_create'=>'business.market.create', 'business_jobs_index'=>'business.jobs.index',
            'business_jobs_create'=>'business.jobs.create', 'business_wallet_cashouts'=>'business.wallet.cashouts',
            'business_wallet_create_cashout'=>'business.wallet.create-cashout', 'user_auth_index'=>'user.auth.index',
            'terms_of_use'=>'document.terms.index', 'privacy_policy'=>'document.privacy.index',
            'cookies_policy'=>'document.cookies.index', 'api_developers'=>'document.developers.index',
            'help_center'=>'document.help.index', 'user_linker_index'=>'user.linker.index',
            'verification_rules'=>'document.verification.index', 'become_author'=>'document.author.index',
        ] as $key=>$name) { $routes[$key] = route($name); }
        $logo = theme_name() === 'dark' ? 'dark.png' : 'light.png';
        $logoFile = public_path('assets/logos/'.$logo);
        $wallet = ['name'=>config('wallet.name'), 'about_link'=>config('wallet.about_link')];
        foreach (['deposit', 'transfer', 'withdraw'] as $operation) {
            $wallet[$operation] = [];
            foreach (['max_amount', 'min_amount', 'commission'] as $field) {
                $wallet[$operation][$field] = config('wallet.'.$operation.'.'.$field);
            }
        }
        $wallet['deposit']['campaign_min_amount'] = config('wallet.deposit.campaign_min_amount', 1);
        return [
            'startup_translations'=>array_intersect_key($messages, array_flip(['auth','chat','create_labels','dd','editor','empty_state','labels','notifications','prompt','settings','story','toast','virtual_cards','wallet'])),
            'translations'=>$messages,
            'assets'=>[
                'images'=>['upload_avatar'=>asset('assets/avatars/upload-avatar.png'), 'bio_avatar'=>asset('assets/avatars/bio-avatar.png')],
                'logos'=>['url'=>asset('assets/logos/'.$logo).(is_file($logoFile) ? '?v='.filemtime($logoFile) : '')],
                'emojis'=>['animated'=>config('emojis.animated')],
            ],
            'translation_service'=>['name'=>config('services.translation.name'), 'url'=>config('services.translation.url'), 'logo_url'=>config('services.translation.logo')],
            'routes'=>$routes, 'sharing'=>['stories'=>config('content.sharing.stories')],
            'links'=>['assets_url'=>asset('/'), 'base_url'=>url('/').'/', 'assets'=>['emoji'=>asset('assets/emoji/img-apple-64').'/'], 'guide_links'=>['publication_rules'=>asset('documents/publication-rules.pdf')]],
            'locale'=>app()->getLocale(), 'locale_name'=>(new Languages)->getLocaleName(),
            'available_locales'=>available_locales(), 'theme'=>theme_name(), 'theme_preference'=>theme_preference_name(),
            'config'=>[
                'reaction_people_enabled'=>(bool) config('post.reactions.people_list_enabled'),
                'features'=>$features, 'app'=>['name'=>config('app.name'), 'currency'=>default_currency()],
                'verification'=>['service_url'=>config('verification.service_url')],
                'validation'=>['user'=>['bio'=>config('user.validation.bio')]],
                'chat'=>['group'=>['invite_expire_days'=>config('chat.group.invite_expire_days')]],
                'user'=>['default_avatar'=>asset(config('user.avatar')), 'default_cover'=>asset(config('user.cover'))],
                'wallet'=>$wallet,
                'sounds'=>[
                    'chat'=>array_combine(['active_chat_message_received','chat_message_sent','background_chat_message_received'], array_map(fn($key)=>asset(config('chat.sounds.'.$key)), ['active_chat_message_received','chat_message_sent','background_chat_message_received'])),
                    'notification'=>['received'=>asset(config('notifications.sounds.notification_received')), 'ui_feedback'=>asset(config('notifications.sounds.ui_feedback'))],
                ],
            ],
            'contacts'=>['support_email'=>config('contacts.support_email'), 'support_phone'=>config('contacts.support_phone'), 'address'=>config('contacts.address')],
        ];
    }
}
