<?php
/*
|--------------------------------------------------------------------------
| Zulors - The Zulors Web Application.
|--------------------------------------------------------------------------
| Author: Mansur Terla. Full-Stack Web Developer, UI/UX Designer.
| Website: www.terla.me
| E-mail: mansurtl.contact@gmail.com
| Instagram: @mansur_terla
| Telegram: @mansurtl_contact
|--------------------------------------------------------------------------
| Copyright (c)  Zulors. All rights reserved.
|--------------------------------------------------------------------------
*/

namespace App\Actions\Chat;

use App\Models\HiddenMessage;
use Illuminate\Database\Eloquent\Collection;

class MessagesLocalDeleteAction
{
	private Collection $messagesList;

	public function __construct(Collection $messagesList) {
		$this->messagesList = $messagesList;
	}

    public function execute(): void
    {
        \Illuminate\Support\Facades\DB::transaction(function (): void {
            $chatIds = $this->messagesList->pluck('chat_id')->unique()->sort()->values();
            \App\Models\Chat::whereIn('id', $chatIds)->orderBy('id')->lockForUpdate()->get();
            $existing = HiddenMessage::where('user_id', me()->id)->whereIn('message_id', $this->messagesList->pluck('id'))
                ->lockForUpdate()->pluck('message_id')->map(fn ($id) => (string) $id)->all();
            $pending = $this->messagesList->reject(fn ($message) => in_array((string) $message->id, $existing, true));
            if ($pending->isEmpty()) return;
            HiddenMessage::insert($pending->map(fn ($message) => [
                'message_id' => $message->id, 'chat_id' => $message->chat_id, 'user_id' => me()->id,
            ])->values()->all());
            foreach ($pending->groupBy('chat_id') as $messages) {
                app(\App\Services\Chat\ChatChangeJournal::class)->append(
                    $messages->first()->chat, 'chat.messages.hidden',
                    ['message_ids' => $messages->pluck('id')->values()->all()], viewerId: (int) me()->id,
                );
            }
        });
    }
}
