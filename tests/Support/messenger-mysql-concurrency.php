<?php

use App\Http\Controllers\Api\User\Chat\ChatController;
use App\Http\Middleware\MessengerTransaction;
use App\Models\{Chat, ChatChange, HiddenMessage, Message, User};
use App\Services\Media\Publication\PublicationFinalizer;
use App\Services\Reaction\ReactionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Queue};
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

// This runner is restricted to the disposable MySQL database started by CI.
if (getenv('APP_ENV') !== 'testing' || !preg_match('/^zulors_(messenger|campaign)_qa$/', (string) getenv('DB_DATABASE'))) {
    throw new RuntimeException('Use only the disposable Messenger/campaign QA database.');
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
require_once dirname(__DIR__).'/Concerns/CreatesMessengerFixtures.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Laravel's console exception renderer can otherwise leave a standalone runner
// with exit status zero. CI must fail for every assertion or worker exception.
set_exception_handler(function (Throwable $error): never {
    fwrite(STDERR, $error::class.': '.$error->getMessage().PHP_EOL);
    exit(1);
});
if (DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== getenv('DB_DATABASE')) {
    throw new RuntimeException('Laravel did not select the isolated MySQL database.');
}
config(['broadcasting.default' => 'null']);
Queue::fake();

function ensure(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function requestAs(int $actorId, string $action, string $chatId, array $payload): void
{
    $actor = User::findOrFail($actorId);
    PublicationFinalizer::asActor($actor, function () use ($actor, $action, $chatId, $payload): void {
        $request = Request::create('/api/messenger/'.$action, 'POST', $payload + ['chat_id' => $chatId, 'expected_actor_id' => $actor->id, 'message_type' => 'text']);
        $request->setUserResolver(fn () => $actor);
        app()->instance('request', $request);
        $response = app(MessengerTransaction::class)->handle($request, function ($request) use ($action, $chatId) {
            $controller = app(ChatController::class);
            return match ($action) {
                'send' => $controller->sendMessage($request),
                'read' => $controller->markAsRead($request, $chatId),
                'hide' => $controller->deleteMessage($request),
                'react' => $controller->addReaction($request, app(ReactionService::class)),
            };
        });
        ensure($response->getStatusCode() === 200, 'Concurrent mutation failed: '.$response->getContent());
    });
}

[$script, $action, $fixturePath, $workerIndex] = array_pad($argv, 4, null);
if ($action) {
    $fixture = json_decode(file_get_contents($fixturePath), true, flags: JSON_THROW_ON_ERROR);
    touch($fixturePath.'.ready-'.$workerIndex);
    $deadline = microtime(true) + 20;
    while (!is_file($fixturePath.'.go') && microtime(true) < $deadline) { clearstatcache(); usleep(10000); }
    ensure(is_file($fixturePath.'.go'), 'Concurrency barrier timed out.');
    requestAs($fixture['actors'][$workerIndex], $action, $fixture['chat'], $fixture['payloads'][$workerIndex]);
    exit(0);
}

function race(string $action, string $chat, array $actors, array $payloads): void
{
    $path = tempnam(sys_get_temp_dir(), 'zulors-messenger-race-');
    file_put_contents($path, json_encode(compact('chat', 'actors', 'payloads'), JSON_THROW_ON_ERROR));
    $workers = [];
    try {
        foreach ([0, 1] as $index) {
            // SSH-tunneled QA databases include network round trips in every
            // query. This budget is separate from production HTTP latency.
            $timeout = max(40, min(300, (int) (getenv('MESSENGER_MYSQL_WORKER_TIMEOUT') ?: 40)));
            $workers[$index] = new Process([PHP_BINARY, __FILE__, $action, $path, (string) $index], timeout: $timeout);
            $workers[$index]->start();
        }
        $deadline = microtime(true) + 20;
        while ((!is_file($path.'.ready-0') || !is_file($path.'.ready-1')) && microtime(true) < $deadline) { clearstatcache(); usleep(10000); }
        ensure(is_file($path.'.ready-0') && is_file($path.'.ready-1'), 'Both MySQL workers must be ready.');
        touch($path.'.go');
        foreach ($workers as $worker) {
            $worker->wait();
            ensure($worker->isSuccessful(), $worker->getOutput().$worker->getErrorOutput());
        }
        echo 'Concurrent '.$action.' requests passed.'.PHP_EOL;
    } finally {
        foreach ($workers as $worker) $worker->stop(0);
        foreach (['', '.ready-0', '.ready-1', '.go'] as $suffix) if (is_file($path.$suffix)) unlink($path.$suffix);
    }
}

$fixtures = new class {
    use \Tests\Concerns\CreatesMessengerFixtures;
    public function create(bool $group = false): array { return $this->messengerConversation($group, false); }
};
[$owner, $recipient, $chat] = $fixtures->create();
$uid = (string) Str::uuid();
race('send', $chat->chat_id, [$owner->id, $owner->id], array_fill(0, 2, ['content' => 'Concurrent same UID', 'client_uid' => $uid]));
ensure($chat->messages()->count() === 1 && ChatChange::where('chat_id', $chat->id)->count() === 1, 'Same UID must commit one message and one journal event.');
race('send', $chat->chat_id, [$owner->id, $owner->id], [
    ['content' => 'Concurrent second', 'client_uid' => (string) Str::uuid()],
    ['content' => 'Concurrent third', 'client_uid' => (string) Str::uuid()],
]);
$ids = $chat->messages()->oldest('id')->pluck('id');
ensure($ids->count() === 3, 'Independent sends must each commit once.');
race('read', $chat->chat_id, [$recipient->id, $recipient->id], [['message_id' => $ids[2]], ['message_id' => $ids[0]]]);
ensure((int) $chat->participants()->where('user_id', $recipient->id)->value('last_read_message_id') === (int) $ids[2], 'Read cursor must not regress.');
race('react', $chat->chat_id, [$owner->id, $recipient->id], array_fill(0, 2, ['message_id' => $ids[0], 'unified_id' => '1f44d']));
$reaction = Message::findOrFail($ids[0])->reactions()->firstOrFail();
ensure(count($reaction->users) === 2 && (int) $reaction->reactions_count === 2, 'Concurrent reactions must retain both participants.');
ensure(Message::findOrFail($ids[0])->reactions()->count() === 1, 'The same emoji must have one shared reaction row.');
race('hide', $chat->chat_id, [$owner->id, $owner->id], array_fill(0, 2, ['message_id' => $ids[0]]));
ensure(HiddenMessage::where('message_id', $ids[0])->where('user_id', $owner->id)->count() === 1, 'Repeated local delete must create one tombstone.');
[$groupOwner, $member, $group] = $fixtures->create(true);
$parent = $group->messages()->create(['chat_uuid' => $group->chat_id, 'user_id' => $member->id, 'content' => 'Retained parent',
    'participant_id' => $group->participants()->where('user_id', $member->id)->value('id')]);
$reply = $group->messages()->create(['chat_uuid' => $group->chat_id, 'user_id' => $groupOwner->id, 'content' => 'Retained reply', 'parent_id' => $parent->id,
    'participant_id' => $group->participants()->where('user_id', $groupOwner->id)->value('id')]);
$group->removeParticipant($member->id);
ensure($parent->fresh()->participant_id === null && $reply->fresh()->parent_id === $parent->id, 'MySQL foreign keys must preserve group history and replies.');
echo "Messenger MySQL concurrency and history migration passed.\n";
