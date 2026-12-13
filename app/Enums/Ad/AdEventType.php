<?php

namespace App\Enums\Ad;

enum AdEventType: string
{
    case IMPRESSION = 'impression';
    case BILLABLE_IMPRESSION = 'billable_impression';
    case UNIQUE_IMPRESSION = 'unique_impression';
    case CLICK = 'click';
    case CTA_CLICK = 'cta_click';
    case REEL_OPEN = 'reel_open';
    case LIKE = 'like';
    case COMMENT = 'comment';
    case SHARE = 'share';
    case SHARE_SHEET_OPENED = 'share_sheet_opened';
    case LINK_COPY = 'link_copy';
    case SAVE = 'save';
    case HIDE = 'hide';
    case REPORT = 'report';
    case VIDEO_START = 'video_start';
    case THREE_SECOND_VIEW = 'three_second_view';
    case SIX_SECOND_VIEW = 'six_second_view';
    case VIDEO_WATCH = 'video_watch';
    case COMPLETED_VIEW = 'completed_view';
    case LANDING_VISIT = 'landing_visit';
    case LEAD = 'lead';
    case CONVERSION = 'conversion';

    /** @return list<string> */
    public static function values(self ...$events): array
    {
        return array_map(static fn (self $event): string => $event->value, $events);
    }

    /** @return list<string> */
    public static function clientTrackableValues(): array
    {
        return array_values(array_diff(self::values(...self::cases()), [self::BILLABLE_IMPRESSION->value]));
    }
}
