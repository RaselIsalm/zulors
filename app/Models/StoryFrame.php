<?php

namespace App\Models;

use App\Enums\Story\StoryType;
use App\Enums\Story\StoryStatus;
use App\Enums\Story\StoryPrivacy;
use App\Support\Casts\ModelTimestampCast;
use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\Text\InteractsWithText;

class StoryFrame extends Model
{
    use InteractsWithText;

    public const PRIVATE_LIKE_UNIFIED_ID = '2764-fe0f';
    
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'type' => StoryType::class,
        'privacy' => StoryPrivacy::class,
        'status' => StoryStatus::class,
        'created_at' => ModelTimestampCast::class,
        'expires_at' => ModelTimestampCast::class,
        'meta' => 'array',
        'is_highlight' => 'boolean'
    ];

    public function scopeActive($query)
    {
        return $query->where('status', StoryStatus::ACTIVE);
    }

    public function scopeRelevantStories($query)
    {
        return $query->active()->whereNotNull('expires_at')->where('expires_at', '>', now());
    }

    public function scopeVisibleTo($query, User $viewer)
    {
        // Selected-user audiences have no persisted recipient list yet: owner only.
        return $query->where(function ($q) use ($viewer) {
            $q->whereHas('story', fn ($story) => $story->where('user_id', $viewer->id))
                ->orWhere('privacy', StoryPrivacy::ALL->value)->orWhereNull('privacy')
                ->orWhere(function ($followers) use ($viewer) {
                    $followers->where('privacy', StoryPrivacy::FOLLOWERS->value)
                        ->whereHas('story', fn ($story) => $story->whereExists(fn ($follow) => $follow->selectRaw('1')
                            ->from('follows')->whereColumn('follows.following_id', 'stories.user_id')
                            ->where('follows.follower_id', $viewer->id)->where('follows.status', 'following')));
                });
        });
    }
    
    public function story()
    {
        return $this->belongsTo(Story::class, 'story_id', 'id');
    }

    public function views()
    {
        return $this->hasMany(StoryView::class, 'story_frame_id', 'id');
    }

    public function reactions()
    {
        return $this->morphMany(Reaction::class, 'reactable', 'reactable_type', 'reactable_id', 'id');
    }

    public function media()
    {
        return $this->morphMany(Media::class, 'mediaable', 'mediaable_type', 'mediaable_id', 'id');
    }

    public function isExpired()
    {
        return empty($this->expires_at) || $this->expires_at->isPast();
    }
}
