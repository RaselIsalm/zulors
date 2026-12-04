<?php

namespace App\Notifications\Business;

use App\Constants\Notifications;
use App\Models\Ad;
use App\Notifications\Traits\HasSystemActor;
use Illuminate\Notifications\Notification;

class AdRenewalFundsLow extends Notification
{
    use HasSystemActor;

    public function __construct(private Ad $ad)
    {
    }

    public function via(): array
    {
        return ['database'];
    }

    public function databaseType(): string
    {
        return Notifications::AD_RENEWAL_FUNDS_LOW;
    }

    public function toDatabase(): array
    {
        return [
            'message_group' => 'campaign',
            'message_key' => 'renewal_funds_low',
            'message_params' => ['title' => html_entity_decode($this->ad->display_title ?? '')],
            'is_viewable' => true,
            'entity' => ['business_url' => route('business.ads.show', $this->ad->id)],
            'actor' => $this->getSystemActor(),
            'metadata' => ['is_viewable' => true],
        ];
    }
}
