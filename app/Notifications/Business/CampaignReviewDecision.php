<?php

namespace App\Notifications\Business;

use App\Constants\Notifications;
use App\Models\Ad;
use App\Notifications\Traits\HasSystemActor;
use Illuminate\Notifications\Notification;

class CampaignReviewDecision extends Notification
{
    use HasSystemActor;

    public function __construct(private Ad $ad, private string $decision, private ?string $reason) {}

    public function via(): array
    {
        return ['database'];
    }

    public function databaseType(): string
    {
        return Notifications::CAMPAIGN_REVIEW_DECISION;
    }

    public function toDatabase(): array
    {
        return [
            'message_group' => 'campaign',
            'message_key' => $this->decision,
            'message_params' => ['title' => $this->ad->campaign_label, 'reason' => $this->reason],
            'is_viewable' => true,
            'entity' => ['business_url' => route('business.ads.show', $this->ad->id)],
            'actor' => $this->getSystemActor(),
            'metadata' => ['is_viewable' => true],
        ];
    }
}
