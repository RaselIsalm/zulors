<?php

namespace Tests\Concerns;

use App\Enums\Chat\ChatType;
use App\Enums\User\UserRole;
use App\Enums\User\UserStatus;
use App\Enums\User\UserType;
use App\Models\Chat;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

trait CreatesMessengerFixtures
{
    protected function messengerUser(string $prefix = 'messenger'): User
    {
        $name = $prefix.'-'.Str::lower(Str::random(8));
        $user = User::create([
            'first_name' => 'Messenger', 'last_name' => 'Tester', 'username' => $name,
            'caption' => '@'.$name, 'email' => $name.'@example.test', 'phone' => '',
            'website' => '', 'bio' => '', 'gender' => 'male', 'last_active' => now()->timestamp,
            'language' => 'en', 'verified' => false, 'tips' => [], 'email_verified_at' => now(),
            'password' => 'unusable-test-password', 'role' => UserRole::USER, 'theme' => 'light',
            'publications_count' => 0, 'followers_count' => 0, 'following_count' => 0,
            'status' => UserStatus::ACTIVE, 'type' => UserType::AUTHOR,
        ]);
        $user->permitSettings()->create([]);

        return $user;
    }

    protected function messengerConversation(bool $group = false, bool $authenticate = true): array
    {
        $owner = $this->messengerUser('owner');
        $member = $this->messengerUser('member');
        $chat = Chat::create(['chat_id' => (string) Str::uuid(), 'type' => $group ? ChatType::GROUP : ChatType::DIRECT]);
        $chat->addParticipant($owner->id);
        $chat->addParticipant($member->id);
        if ($group) {
            $chat->group()->create(['user_id' => $owner->id, 'name' => 'Private test group']);
        }
        if ($authenticate) Sanctum::actingAs($owner);

        return [$owner, $member, $chat];
    }

    protected function messengerSend(Chat $chat, string $content = 'Test message', array $extra = [])
    {
        return $this->postJson('/api/messenger/send', [
            'chat_id' => $chat->chat_id, 'content' => $content, 'client_uid' => (string) Str::uuid(), ...$extra,
        ]);
    }
}
