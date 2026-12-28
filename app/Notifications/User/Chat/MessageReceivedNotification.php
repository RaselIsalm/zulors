<?php

namespace App\Notifications\User\Chat;

use App\Models\Message;
use Illuminate\Support\Str;
use App\Constants\Notifications;
use Illuminate\Notifications\Notification;
use App\Notifications\Channels\WebPushChannel;
use App\Http\Resources\User\Chat\MessageResource;
use App\Services\Notifications\NotificationActionTokenService;
use App\Services\Notifications\UnreadBadgeCountService;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Support\Carbon;

class MessageReceivedNotification extends Notification
{
    public $notificationType = Notifications::CHAT_MESSAGE_RECEIVED;

    public function __construct(
        private ?Message $messageData = null,
        private bool $includePush = true,
    ) {}

    public function broadcastType(): string
    {
        return 'chat.notification';
    }

    public function via(object $notifiable): array
    {
        if($this->includePush
            && $this->messageData
            && $notifiable->pushNotificationSettings?->direct_messages
            && ! $this->isMutedFor($notifiable)
            && config('notifications.push.enabled')) {
            return [WebPushChannel::class, 'broadcast'];
        }

        return ['broadcast'];
    }

    public function pushSkipReason(object $notifiable): ?string
    {
        if(! $this->includePush) {
            return 'push_deferred';
        }

        if(! $this->messageData) {
            return 'message_missing';
        }

        if(! config('notifications.push.enabled')) {
            return 'push_disabled';
        }

        if(! $notifiable->pushNotificationSettings?->direct_messages) {
            return 'notification_setting_disabled';
        }

        if($this->isMutedFor($notifiable)) {
            return 'chat_muted';
        }

        return null;
    }

    public function toBroadcast(): BroadcastMessage
    {
        return new BroadcastMessage([
            'data' => ($this->messageData) ? MessageResource::make($this->messageData)->resolve() : []
        ]);
    }

    public function toPush(object $notifiable): array
    {
        $sender = $this->messageData?->user;
        $chatUuid = $this->messageData?->chat_uuid;
        $text = trim((string) ($this->messageData?->content ?? ''));
        $messageType = $this->messageData?->type?->value ?? (string) ($this->messageData?->type ?? 'text');
        $payloadType = match ($messageType) {
            'audio' => 'voice',
            'image' => 'image',
            'video', 'video_circle' => 'video',
            default => 'text',
        };
        $previewLabel = match ($payloadType) {
            'voice' => 'Voice message',
            'image' => 'Photo',
            'video' => 'Video',
            default => __('notifications.chat.message_received', locale: $notifiable->language),
        };
        $showPreview = $notifiable->pushNotificationSettings?->show_message_preview ?? true;
        $body = ($showPreview && filled($text))
            ? Str::limit(html_entity_decode(strip_tags($text)), 140)
            : $previewLabel;
        $actionToken = ($chatUuid)
            ? app(NotificationActionTokenService::class)->make(
                userId: $notifiable->id,
                chatUuid: $chatUuid,
                actions: ['reply', 'read', 'mute'],
                messageId: $this->messageData?->id
            )
            : null;

        $url = url($chatUuid ? "/messenger/c/{$chatUuid}" : '/messenger');
        if($chatUuid && $this->messageData?->id) {
            $url .= '?message_id=' . rawurlencode((string) $this->messageData->id);
        }

        return [
            'title' => $sender?->name ?: config('app.name', 'Zulors'),
            'body' => $body,
            'url' => $url,
            'type' => $this->notificationType,
            'channel_id' => 'zulors_messages',
            'data' => [
                'chat_id' => $chatUuid,
                'chat_pk' => $this->messageData?->chat_id,
                'message_id' => $this->messageData?->id,
                'message_text' => $showPreview ? html_entity_decode(strip_tags($text)) : null,
                'chat_message_type' => $messageType,
                'type' => $payloadType,
                'preview_label' => $previewLabel,
                'preview_text' => $body,
                'created_at' => $this->messageData?->created_at?->toJSON(),
                'notification_id' => $chatUuid && $this->messageData?->id
                    ? "chat:{$chatUuid}:{$this->messageData->id}"
                    : null,
                'sender_id' => $sender?->id,
                'sender_name' => $sender?->name,
                'sender_username' => $sender?->username,
                'sender_avatar_url' => $sender?->avatar_url,
                'action_token' => $actionToken,
                'badge_count' => app(UnreadBadgeCountService::class)->forUser($notifiable),
            ],
        ];
    }

    private function isMutedFor(object $notifiable): bool
    {
        $mutedUntil = $this->messageData?->chat
            ?->participants()
            ->where('user_id', $notifiable->id)
            ->value('notifications_muted_until');

        return filled($mutedUntil) && now()->lt(Carbon::parse($mutedUntil));
    }
}
