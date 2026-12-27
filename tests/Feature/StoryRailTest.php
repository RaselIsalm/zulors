<?php

namespace Tests\Feature;

use App\Enums\Media\MediaStatus;
use App\Enums\Media\MediaType;
use App\Enums\Media\MediaVisibility;
use App\Enums\Story\StoryPrivacy;
use App\Enums\Story\StoryStatus;
use App\Enums\Story\StoryType;
use App\Enums\User\UserStatus;
use App\Models\Story;
use App\Models\StoryFrame;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class StoryRailTest extends TestCase
{
    use RefreshDatabase;

    public function test_story_rail_fills_an_empty_feed_with_follow_suggestions(): void
    {
        $viewer = $this->createUser('rail-viewer', 'Dhaka', 'BD');
        $suggestion = $this->createUser('rail-suggestion', 'Dhaka', 'BD');

        $payload = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/stories/rail')
            ->assertOk()
            ->json('data');

        $this->assertSame(0, $payload['meta']['story_count']);
        $this->assertSame(1, $payload['meta']['suggestion_count']);
        $this->assertSame('suggestion', $payload['items'][0]['type']);
        $this->assertSame($suggestion->id, $payload['items'][0]['user']['id']);
        $this->assertSame('same_city', $payload['items'][0]['reason']);
    }

    public function test_story_rail_shows_up_to_eight_unique_suggestions_when_no_one_followed_has_a_story(): void
    {
        $viewer = $this->createUser('rail-eight-viewer', 'Dhaka', 'BD');
        for ($index = 1; $index <= 10; $index++) {
            $this->createUser("rail-eight-{$index}", 'Dhaka', 'BD');
        }

        $payload = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/stories/rail?limit=12')
            ->assertOk()
            ->json('data');

        $suggestions = collect($payload['items'])->where('type', 'suggestion');
        $this->assertCount(8, $suggestions);
        $this->assertSame(8, $payload['meta']['suggestion_count']);
        $this->assertCount(8, $suggestions->pluck('user.id')->unique());
    }

    public function test_story_rail_shows_followed_users_active_stories_before_three_suggestions(): void
    {
        $viewer = $this->createUser('rail-active-viewer');
        $followed = $this->createUser('rail-active-followed');
        for ($index = 1; $index <= 6; $index++) {
            $this->createUser("rail-active-recommendation-{$index}");
        }

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/relations/follow/user', ['id' => $followed->id])
            ->assertOk();

        $story = $this->createStory($followed);
        $this->createStoryFrame($story);

        $payload = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/stories/rail?limit=12')
            ->assertOk()
            ->json('data');

        $this->assertSame('story', $payload['items'][0]['type']);
        $this->assertSame($followed->id, $payload['items'][0]['user']['id']);
        $this->assertSame(3, $payload['meta']['suggestion_count']);
        $this->assertSame(
            ['story', 'suggestion', 'suggestion', 'suggestion'],
            collect($payload['items'])->pluck('type')->all()
        );
    }

    public function test_story_rail_can_load_stories_and_suggestions_independently(): void
    {
        $viewer = $this->createUser('rail-split-viewer', 'Dhaka', 'BD');
        $storyOwner = $this->createUser('rail-split-owner', 'Dhaka', 'BD');
        $suggestion = $this->createUser('rail-split-suggestion', 'Dhaka', 'BD');
        $story = $this->createStory($storyOwner);
        $this->createStoryFrame($story);

        $storyPayload = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/stories/rail?include_suggestions=0')
            ->assertOk()
            ->json('data');

        $this->assertSame(1, $storyPayload['meta']['story_count']);
        $this->assertSame(0, $storyPayload['meta']['suggestion_count']);
        $this->assertSame(['story'], collect($storyPayload['items'])->pluck('type')->unique()->values()->all());

        $suggestionPayload = $this->getJson('/api/stories/rail?part=suggestions')
            ->assertOk()
            ->json('data');

        $this->assertSame(1, $suggestionPayload['meta']['story_count']);
        $this->assertSame(1, $suggestionPayload['meta']['suggestion_count']);
        $this->assertSame(['suggestion'], collect($suggestionPayload['items'])->pluck('type')->unique()->values()->all());
        $this->assertSame($suggestion->id, $suggestionPayload['items'][0]['user']['id']);
    }

    public function test_following_a_suggestion_moves_it_into_the_story_rail(): void
    {
        $viewer = $this->createUser('rail-follow-viewer');
        $followed = $this->createUser('rail-followed');

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/relations/follow/user', ['id' => $followed->id])
            ->assertOk()
            ->assertJsonPath('data.relationship.follow.following', true);

        $story = $this->createStory($followed);
        $this->createStoryFrame($story);

        $items = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/stories/rail')
            ->assertOk()
            ->json('data.items');

        $storyItem = collect($items)->firstWhere('user.id', $followed->id);

        $this->assertNotNull($storyItem);
        $this->assertSame('story', $storyItem['type']);
        $this->assertSame($story->story_uuid, $storyItem['story_uuid']);
        $this->assertCount(0, collect($items)->where('type', 'suggestion')->where('user.id', $followed->id));
    }

    public function test_focused_story_returns_only_selected_author_and_rail_has_preview(): void
    {
        $viewer = $this->createUser('rail-focus-viewer');
        $first = $this->createStory($this->createUser('rail-focus-first'));
        $second = $this->createStory($this->createUser('rail-focus-second'));
        $this->createStoryFrame($first);
        $this->createStoryFrame($second);

        $this->actingAs($viewer)->withoutMiddleware();
        $focusedResponse = $this->getJson("/api/stories/stories/{$first->story_uuid}?focus=1")->assertOk();
        $focused = $focusedResponse->json('data');
        $this->assertCount(1, $focused);
        $this->assertSame($first->story_uuid, $focused[0]['story_uuid']);

        $legacy = $this->getJson("/api/stories/stories/{$first->story_uuid}")
            ->assertOk()->json('data');
        $this->assertCount(2, $legacy);

        $rail = $this->getJson('/api/stories/rail?include_suggestions=0')
            ->assertOk()->json('data.items');
        $this->assertNotEmpty(collect($rail)->firstWhere('story_uuid', $first->story_uuid)['preview_url']);
    }

    public function test_story_rail_exposes_stories_after_first_page(): void
    {
        $viewer = $this->createUser('rail-pages-viewer');
        for($index = 0; $index < 25; $index++) {
            $this->createStoryFrame($this->createStory($this->createUser("rail-pages-{$index}")));
        }

        $this->actingAs($viewer)->withoutMiddleware();
        $firstPage = $this->getJson('/api/stories/rail?include_suggestions=0')
            ->assertOk()->json('data');
        $secondPage = $this->getJson('/api/stories/rail?include_suggestions=0&offset=24')
            ->assertOk()->json('data');

        $this->assertCount(24, $firstPage['items']);
        $this->assertSame(24, $firstPage['meta']['next_offset']);
        $this->assertCount(1, $secondPage['items']);
        $this->assertNull($secondPage['meta']['next_offset']);
        $this->assertCount(25, collect($firstPage['items'])->concat($secondPage['items'])->pluck('story_uuid')->unique());
    }

    private function createStory(User $user): Story
    {
        return Story::query()->create([
            'story_uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'updated_at' => now(),
        ]);
    }

    private function createStoryFrame(Story $story): StoryFrame
    {
        $frame = $story->frames()->create([
            'content' => null,
            'status' => StoryStatus::ACTIVE,
            'type' => StoryType::IMAGE,
            'privacy' => StoryPrivacy::ALL,
            'views_count' => 0,
            'is_highlight' => false,
            'duration_seconds' => 10,
            'meta' => [],
            'created_at' => now(),
            'expires_at' => now()->addHours(24),
        ]);

        $frame->media()->create([
            'source_path' => 'testing/story-rail.jpg',
            'thumbnail_path' => '',
            'type' => MediaType::IMAGE,
            'status' => MediaStatus::PROCESSED,
            'disk' => 'local',
            'thumbnail_disk' => 'local',
            'extension' => 'jpg',
            'thumbnail_size' => '',
            'visibility' => MediaVisibility::VISIBLE,
            'mime' => 'image/jpeg',
            'size' => '1024',
            'order' => 0,
            'metadata' => [],
        ]);

        return $frame;
    }

    private function createUser(string $username, ?string $city = null, ?string $country = null): User
    {
        $user = User::query()->create([
            'first_name' => 'Rail',
            'last_name' => 'Tester',
            'username' => $username,
            'caption' => '@' . $username,
            'email' => "{$username}@example.test",
            'phone' => '',
            'website' => '',
            'bio' => '',
            'country' => $country,
            'city' => $city,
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
            'role' => 'user',
            'theme' => 'light',
            'publications_count' => 0,
            'followers_count' => 0,
            'following_count' => 0,
            'status' => UserStatus::ACTIVE,
            'type' => 'author',
        ]);

        $user->permitSettings()->create();

        return $user;
    }
}
