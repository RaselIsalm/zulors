<?php
namespace Tests\Support;

use App\Enums\NotificationType;
use App\Enums\Ad\AdStatus;
use App\Enums\Media\{MediaStatus, MediaType};
use App\Models\Post;
use App\Models\User;
use App\Models\UserNotificationSettings;
use App\Enums\User\{UserType, UserRole, UserStatus};
use Illuminate\Support\Facades\Hash;

class AdBuilderFixtures
{
    /**
     * Local browser fixtures. Serve the image and video responses from Playwright.
     */
    public static function createReviewDrafts(User $owner): array
    {
        $video = $owner->advertising()->create([
            'status' => AdStatus::DRAFT, 'source_type' => 'creative', 'type' => 'video',
            'title' => str_repeat('দীর্ঘ বাংলা বিজ্ঞাপনের শিরোনাম ', 3),
            'content' => 'A campaign with a portrait Reel and accessible preview controls.',
            'total_budget' => 20.01, 'price_per_view' => .05,
            'placement_flags' => ['feed', 'reels', 'sidebar'],
            'cta_type' => 'SEND_MESSAGE', 'cta_text' => 'Message', 'destination_type' => 'zulors_message',
            'message_greeting' => 'Hello from the preview',
            'media_presentation' => ['reels' => ['approved' => true, 'x' => 35, 'y' => 50]],
        ]);
        $video->media()->create([
            'source_path' => 'ad-review-e2e/landscape.mp4', 'type' => MediaType::VIDEO, 'status' => MediaStatus::PROCESSED,
            'disk' => 'public', 'mime' => 'video/mp4', 'extension' => 'mp4', 'size' => 5000,
            'metadata' => ['dimensions' => ['width' => 320, 'height' => 180]],
        ]);
        $reel = $video->media()->create([
            'source_path' => 'ad-review-e2e/portrait.mp4', 'type' => MediaType::VIDEO, 'status' => MediaStatus::PROCESSED,
            'disk' => 'public', 'mime' => 'video/mp4', 'extension' => 'mp4', 'size' => 5000,
            'metadata' => ['dimensions' => ['width' => 180, 'height' => 320]],
        ]);
        $video->update(['reels_media_id' => $reel->id]);

        $post = Post::withoutEvents(fn () => Post::create([
            'user_id' => $owner->id, 'type' => 'image', 'status' => 'active',
            'title' => 'Local gallery fixture', 'content' => 'Two images in order.',
        ]));
        foreach (['first.png', 'second.png'] as $file) {
            $post->media()->create([
                'source_path' => 'ad-review-e2e/'.$file, 'type' => MediaType::IMAGE, 'status' => MediaStatus::PROCESSED,
                'disk' => 'public', 'mime' => 'image/png', 'extension' => 'png', 'size' => 120,
                'metadata' => ['dimensions' => ['width' => 24, 'height' => 24]],
            ]);
        }
        $gallery = $owner->advertising()->create([
            'status' => AdStatus::DRAFT, 'source_type' => 'post', 'source_post_id' => $post->id,
            'type' => 'image', 'title' => $post->title, 'content' => $post->content,
            'total_budget' => 20, 'placement_flags' => ['feed'], 'cta_type' => 'NO_BUTTON',
        ]);

        return [route('business.ads.edit', $video, false), route('business.ads.edit', $gallery, false)];
    }

    public static function createUser(string $username, UserType $type = UserType::AUTHOR): User
    {
        $user = User::query()->create([
            'first_name' => 'Test',
            'last_name' => 'User',
            'username' => $username,
            'caption' => '@' . $username,
            'email' => "{$username}@example.com",
            'phone' => '',
            'website' => '',
            'bio' => '',
            'country' => null,
            'city' => null,
            'birth_day' => null,
            'birth_month' => null,
            'birth_year' => null,
            'age' => null,
            'gender' => 'male',
            'last_active' => now()->timestamp,
            'language' => 'en',
            'avatar' => null,
            'cover' => null,
            'verified' => false,
            'tips' => [],
            'email_verified_at' => now(),
            'password' => Hash::make('password'),
            'role' => UserRole::USER,
            'theme' => 'light',
            'publications_count' => 0,
            'followers_count' => 0,
            'following_count' => 0,
            'status' => UserStatus::ACTIVE,
            'type' => $type,
        ]);

        UserNotificationSettings::query()->create([
            'user_id' => $user->id,
            'type' => NotificationType::EMAIL,
        ]);

        UserNotificationSettings::query()->create([
            'user_id' => $user->id,
            'type' => NotificationType::PUSH,
        ]);

        return $user;
    }

}
