<?php

namespace Tests\Feature;

use App\Enums\Post\PostStatus;
use App\Enums\Post\PostType;
use App\Enums\User\UserRole;
use App\Enums\User\UserStatus;
use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfilePostsEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_profile_page_is_limited_to_ten_and_username_cursor_pages_continue(): void
    {
        $viewer = $this->createUser('viewer', 'viewer@example.test');
        $profile = $this->createUser('profile_owner', 'profile-owner@example.test');

        foreach(range(1, 12) as $index) {
            $this->createPost($profile, PostType::TEXT, now()->addSeconds($index));
        }

        $firstPage = $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/profile/profile/posts?username=profile_owner&filter[type]=posts&filter[cursor]=0')
            ->assertOk()
            ->json('data');

        $this->assertCount(10, $firstPage);
        $cursor = (int) end($firstPage)['id'];

        $nextPage = $this->getJson("/api/profile/profile/posts?username=profile_owner&filter[type]=posts&filter[cursor]={$cursor}")
            ->assertOk()
            ->json('data');

        $this->assertCount(2, $nextPage);
        $this->assertLessThan($cursor, (int) $nextPage[0]['id']);
        $this->assertEmpty(array_intersect(
            array_column($firstPage, 'id'),
            array_column($nextPage, 'id')
        ));
    }

    public function test_profile_posts_endpoint_keeps_numeric_id_compatibility_and_media_filter(): void
    {
        $viewer = $this->createUser('viewer', 'viewer@example.test');
        $profile = $this->createUser('profile_owner', 'profile-owner@example.test');

        foreach(range(1, 12) as $index) {
            $this->createPost($profile, $index % 2 ? PostType::TEXT : PostType::IMAGE, now()->addSeconds($index));
        }

        $this->actingAs($viewer, 'sanctum');

        $numericIdPage = $this->getJson("/api/profile/profile/posts?id={$profile->id}&filter[type]=posts&filter[cursor]=0")
            ->assertOk()
            ->json('data');
        $this->assertCount(10, $numericIdPage);

        $mediaPage = $this->getJson('/api/profile/profile/posts?username=profile_owner&filter[type]=media&filter[cursor]=0')
            ->assertOk()
            ->json('data');
        $this->assertCount(6, $mediaPage);
        foreach($mediaPage as $post) {
            $this->assertNotSame(PostType::TEXT->value, $post['type']);
        }
    }

    private function createPost(User $author, PostType $type, $createdAt): Post
    {
        return $author->posts()->create([
            'content' => 'Profile timeline test post',
            'type' => $type,
            'status' => PostStatus::ACTIVE,
            'created_at' => $createdAt,
        ]);
    }

    private function createUser(string $username, string $email): User
    {
        return User::query()->create([
            'first_name' => 'Profile',
            'last_name' => 'Timeline',
            'username' => $username,
            'caption' => '@'.$username,
            'email' => $email,
            'phone' => '',
            'website' => '',
            'password' => 'password',
            'last_active' => now()->timestamp,
            'language' => 'en',
            'gender' => 'male',
            'tips' => [],
            'role' => UserRole::USER,
            'status' => UserStatus::ACTIVE,
            'type' => 'author',
        ]);
    }
}
