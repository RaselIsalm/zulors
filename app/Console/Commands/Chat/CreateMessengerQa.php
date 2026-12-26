<?php

namespace App\Console\Commands\Chat;

use App\Enums\Chat\{ChatType, GroupPrivacy, GroupVisibility};
use App\Enums\User\{UserRole, UserStatus, UserType};
use App\Models\{Chat, User};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB, Hash};
use Illuminate\Support\Str;

final class CreateMessengerQa extends Command
{
    protected $signature = 'messenger:qa-fixture {--create : Create isolated actors and private conversations}';
    protected $description = 'Create or show the dedicated Messenger QA fixture. Credentials stay in a private 0600 file.';
    public function handle(): int
    {
        $file = (string) config('chat.qa_fixture_path', storage_path('app/private/messenger-qa.json'));
        if (is_file($file)) {
            $fixture = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            foreach ($fixture['accounts'] as $account) {
                abort_unless(User::whereKey($account['id'])->where('username', $account['username'])
                    ->where('email', $account['username'].'@messenger-qa.example.test')->exists(), 409, 'QA fixture identity no longer matches. Review the private manifest.');
            }
            $this->line('Existing QA fixture: '.$file);
            $this->line(json_encode($fixture['chats'], JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        }
        if (! $this->option('create')) {
            $this->line('No QA fixture exists. Run messenger:qa-fixture --create to create dedicated test actors.');
            return self::SUCCESS;
        }
        $namespace = 'messenger-qa-'.Str::lower(Str::random(10));
        $created = false;
        try {
        DB::transaction(function () use ($namespace, $file, &$created): void {
            $accounts = [];
            foreach (['sender', 'recipient', 'outsider'] as $role) {
                $username = $namespace.'-'.$role;
                $password = Str::password(32);
                $user = User::create([
                    'first_name' => 'Messenger QA', 'last_name' => ucfirst($role), 'username' => $username,
                    'caption' => '@'.$username, 'email' => $username.'@messenger-qa.example.test', 'phone' => '', 'website' => '', 'bio' => 'Dedicated Messenger QA account.',
                    'gender' => 'male', 'last_active' => now()->timestamp, 'language' => 'en', 'verified' => false, 'tips' => [],
                    'email_verified_at' => now(), 'password' => Hash::make($password), 'role' => UserRole::USER,
                    'theme' => 'light', 'publications_count' => 0, 'followers_count' => 0, 'following_count' => 0,
                    'status' => UserStatus::ACTIVE, 'type' => UserType::AUTHOR,
                ]);
                $user->permitSettings()->create([]);
                $user->privacySettings()->create(['search_privacy' => true]);
                $accounts[$role] = ['id' => $user->id, 'username' => $username, 'password' => $password];
            }
            $chats = [];
            foreach (['source' => ['sender', 'recipient'], 'destination' => ['sender', 'outsider'], 'group' => ['sender', 'recipient']] as $name => $roles) {
                $chat = Chat::create(['chat_id' => (string) Str::uuid(), 'type' => $name === 'group' ? ChatType::GROUP : ChatType::DIRECT]);
                foreach ($roles as $role) $chat->addParticipant($accounts[$role]['id']);
                if ($name === 'group') $chat->group()->create(['user_id' => $accounts['sender']['id'],
                    'name' => '[QA] Messenger reliability', 'visibility' => GroupVisibility::HIDDEN, 'privacy' => GroupPrivacy::REQUEST]);
                $chats[$name] = $chat->chat_id;
            }
            if (! is_dir(dirname($file))) mkdir(dirname($file), 0700, true);
            $handle = fopen($file, 'x');
            if (! $handle) throw new \RuntimeException('Cannot create private QA manifest.');
            $created = true;
            chmod($file, 0600);
            try {
                $json = json_encode(['created_at' => now()->toIso8601String(), 'accounts' => $accounts, 'chats' => $chats], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
                if (fwrite($handle, $json) !== strlen($json)) throw new \RuntimeException('Private QA manifest could not be saved completely.');
            }
            finally { fclose($handle); }
        });
        } catch (\Throwable $error) {
            if ($created && is_file($file)) unlink($file);
            throw $error;
        }
        $this->info('Dedicated QA actors and private chats created. Private credentials: '.$file);
        return self::SUCCESS;
    }
}
