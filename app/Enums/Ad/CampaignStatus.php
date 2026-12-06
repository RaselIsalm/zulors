<?php

namespace App\Enums\Ad;

use App\Models\Ad;

enum CampaignStatus: string
{
    case DRAFT = 'draft';
    case IN_REVIEW = 'in_review';
    case ACTIVE = 'active';
    case SCHEDULED = 'scheduled';
    case PAUSED = 'paused';
    case NEEDS_ATTENTION = 'needs_attention';
    case COMPLETED = 'completed';
    case ARCHIVED = 'archived';

    public static function fromCampaign(Ad $ad): self
    {
        return match (true) {
            (bool) $ad->archived_at => self::ARCHIVED,
            $ad->status === null || $ad->status === AdStatus::DRAFT => self::DRAFT,
            $ad->approval === AdApproval::REJECTED => self::NEEDS_ATTENTION,
            $ad->status === AdStatus::COMPLETED => self::COMPLETED,
            $ad->approval !== AdApproval::APPROVED => self::IN_REVIEW,
            $ad->end_at?->lte(now()) === true
                || ((! $ad->renew_once || $ad->renewal_outcome) && (float) $ad->spent_budget >= (float) $ad->total_budget) => self::COMPLETED,
            filled($ad->pause_reason) && $ad->pause_reason !== 'admin_pause' => self::NEEDS_ATTENTION,
            $ad->status === AdStatus::PAUSED => self::PAUSED,
            $ad->start_at?->isFuture() === true => self::SCHEDULED,
            default => self::ACTIVE,
        };
    }

    public function label(): string
    {
        return __(match ($this) {
            self::DRAFT => 'Draft',
            self::IN_REVIEW => 'In Review',
            self::ACTIVE => 'Active',
            self::SCHEDULED => 'Scheduled',
            self::PAUSED => 'Paused',
            self::NEEDS_ATTENTION => 'Needs Attention',
            self::COMPLETED => 'Completed',
            self::ARCHIVED => 'Archived',
        });
    }
}
