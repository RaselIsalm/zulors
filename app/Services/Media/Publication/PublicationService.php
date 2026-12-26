<?php

namespace App\Services\Media\Publication;

use App\Exceptions\MediaAdmissionException;
use App\Jobs\Media\CleanupPublication;
use App\Jobs\Media\ProcessPublicationItem;
use App\Jobs\Media\ProcessAdCreative;
use App\Models\Chat;
use App\Models\Comment;
use App\Models\MediaPublication;
use App\Models\MediaPublicationItem;
use App\Models\User;
use App\Services\Media\Cloudflare\R2DirectUploadService;
use App\Services\Safety\SafetyService;
use Aws\S3\Exception\S3Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PublicationService
{
    public function __construct(private R2DirectUploadService $r2) {}

    public function enabled(User $user): bool
    {
        $allowed = array_map('strval', config('media.publications.allowed_user_ids', []));
        return (bool) config('media.publications.enabled')
            && (empty($allowed) || in_array((string) $user->id, $allowed, true))
            && $this->r2->isConfigured();
    }

    public function uploadConcurrency(): int
    {
        return $this->r2->publicationUploadConcurrency();
    }

    public function assertMayPublish(User $user, array $payload): void
    {
        abort_unless($user->status === \App\Enums\User\UserStatus::ACTIVE, 403, 'Account is not active.');
        if(app(SafetyService::class)->isFrozen($user)) {
            throw new MediaAdmissionException('publishing_paused', 'Publishing is temporarily paused for this account.');
        }
        if($payload['kind'] === 'chat') {
            $chat = Chat::where('chat_id', $payload['chat_id'])->whereHas('participants', fn($q) => $q->where('user_id', $user->id))->first();
            abort_unless($chat, 403, 'Chat membership is required.');
            app(\App\Services\Chat\ConversationAccess::class)->assertMaySend($chat, $user);
            if(! empty($payload['parent_id'])) {
                abort_unless($chat->messages()->excludeDeleted()->whereKey($payload['parent_id'])->where('is_deleted', false)->exists(), 422, 'Reply target is unavailable.');
            }
        }
        if($payload['kind'] === 'comment') {
            $post = \App\Models\Post::activeById($payload['post_id'] ?? 0)->first();
            abort_unless($post, 422, 'Publication is no longer available.');
            if(($payload['comment_mode'] ?? 'create') === 'edit') {
                $comment = Comment::where('post_id', $post->id)->whereKey($payload['comment_id'] ?? 0)->first();
                abort_unless($comment && (int) $comment->user_id === (int) $user->id
                    && \Illuminate\Support\Carbon::parse($comment->getRawOriginal('created_at'))->gte(now()->subMinutes(15)), 403, 'This comment can no longer be edited.');
            } elseif(! empty($payload['parent_id'])) {
                abort_unless($post->comments()->whereKey($payload['parent_id'])->exists(), 422, 'Reply target is unavailable.');
            }
        }
    }

    public function create(User $user, array $payload): MediaPublication
    {
        $hash = hash('sha256', json_encode($this->canonical($payload), JSON_THROW_ON_ERROR));
        // Admission is short and performs no R2 requests. This shared lock also protects the global quota.
        return Cache::lock('media-publications:admission', 15)->block(5, function () use ($user, $payload, $hash) {
            return DB::transaction(function () use ($user, $payload, $hash) {
                $existing = MediaPublication::where('user_id', $user->id)->where('client_uid', $payload['client_uid'])->first();
                if($existing) {
                    abort_unless(hash_equals($existing->request_hash, $hash), 409, 'This publication identifier already belongs to different content.');
                    return $existing->load('items');
                }
                abort_unless($this->enabled($user), 503, 'Background publishing is unavailable.');
                abort_unless($payload['kind'] === 'ad_creative' || in_array($payload['kind'], config('media.publications.kinds'), true), 503, 'This publication type is not enabled.');
                $this->assertMayPublish($user, $payload);
                if (! ($payload['append'] ?? false)) {
                    $this->cancelPreviousStagedCreatives($user, $payload);
                }
                if($payload['kind'] === 'story') {
                    abort_if(($user->story?->activeFramesCount() ?? 0) >= (int) config('story.max_frames_per_story', 10), 422, 'Story frame limit reached.');
                }
                $hasVideo = collect($payload['items'])->contains('type', 'video');
                $campaignQueue = $payload['kind'] === 'ad_creative' && ($payload['append'] ?? false);
                if (! $campaignQueue) $this->assertCapacity($user, $hasVideo);
                $profile = MediaEncodingProfile::defaults();
                $publication = MediaPublication::create([
                    'id' => (string) Str::uuid(), 'user_id' => $user->id, 'client_uid' => $payload['client_uid'],
                    'request_hash' => $hash, 'kind' => $payload['kind'], 'status' => $campaignQueue ? 'queued' : 'uploading',
                    'has_video' => $hasVideo, 'payload' => $payload, 'profile' => $profile,
                    'campaign_media_batch_id' => $payload['campaign_media_batch_id'] ?? null,
                    'expires_at' => now()->addHours(72),
                ]);
                foreach($payload['items'] as $position => $item) {
                    $publication->items()->create([
                        'id' => (string) Str::uuid(), 'client_uid' => $item['client_uid'], 'position' => $position,
                        'name' => $item['name'], 'mime' => $item['mime'], 'type' => $item['type'],
                        'size' => $item['size'], 'metadata' => $item,
                    ]);
                }
                return $publication->load('items');
            });
        });
    }

    private function canonical(array $value): array
    {
        if(! array_is_list($value)) ksort($value);
        foreach($value as &$entry) if(is_array($entry)) $entry = $this->canonical($entry);
        return $value;
    }

    private function assertCapacity(User $user, bool $video, ?string $excludeId = null, bool $campaignQueue = false, bool $library = false): void
    {
        $pending = MediaPublication::whereNotIn('status', ['published', 'cancelled'])->where('expires_at', '>', now());
        if($excludeId) $pending->whereKeyNot($excludeId);
        if ($library) {
            $active = $pending->whereNotNull('campaign_media_batch_id')->whereIn('status', ['uploading', 'processing']);
            if ((clone $active)->count() >= 20 || (clone $active)->where('user_id', $user->id)->count() >= 8) {
                throw new MediaAdmissionException('video_capacity_full', 'Campaign library processing is busy. The batch will continue when capacity is available.');
            }

            return;
        }
        $pending->whereNull('campaign_media_batch_id');
        $managed = fn ($query) => $query->where('kind', 'ad_creative')
            ->whereNotNull('payload->append')->where('payload->append', true);
        $account = (clone $pending)->where('user_id', $user->id)->whereNot($managed);
        $userLimit = (int) config('media.publications.per_user_limit', 2);
        if (! $campaignQueue && $userLimit > 0 && $account->count() >= $userLimit) {
            throw new MediaAdmissionException('user_capacity_full', 'You have reached the active upload limit. Remove or finish another upload before starting a new one.');
        }
        if($video) {
            $campaignVideo = $campaignQueue ? fn ($query) => $query->where('kind', 'ad_creative') : $managed;
            $videos = (clone $pending)->where('has_video', true)
                ->where(fn ($query) => $query->whereNot($campaignVideo)->orWhereIn('status', ['uploading', 'processing']));
            if((clone $videos)->count() >= max(1, config('media.publications.video_limit'))) {
                throw new MediaAdmissionException('video_capacity_full', 'Video processing capacity is full. Try again after current videos finish.');
            }
            $oldest = (clone $videos)->whereHas('items', fn($q) => $q->whereIn('status', ['uploaded', 'processing'])
                ->where('queued_at', '<', now()->subSeconds(config('media.publications.max_queue_age_seconds'))))->exists();
            if($oldest) {
                throw new MediaAdmissionException('video_backlog', 'Video processing is backed up. Try again later.');
            }
        }
    }

    public function admitCampaignTransfer(MediaPublication $publication): void
    {
        if ($publication->status !== 'queued') return;

        Cache::lock('media-publications:admission', 15)->block(5, function () use ($publication) {
            $this->locked($publication->id, function ($current) {
                if ($current->status !== 'queued') return;
                abort_if($current->expires_at->isPast(), 410, 'This upload has expired.');
                $this->assertMayPublish($current->user, $current->payload);
                $this->assertCapacity($current->user, $current->has_video, $current->id, campaignQueue: true,
                    library: $current->campaign_media_batch_id !== null);
                $current->update(['status' => 'uploading']);
            });
        });
    }

    /**
     * A campaign editor can have only one unattached creative selection at a time.
     * Replacing it cancels its earlier staged publications without touching other editors.
     */
    private function cancelPreviousStagedCreatives(User $user, array $payload): void
    {
        if (($payload['kind'] ?? null) !== 'ad_creative' || empty($payload['editor'])) {
            return;
        }

        $previous = MediaPublication::query()
            ->where('user_id', $user->id)
            ->where('kind', 'ad_creative')
            ->whereNull('campaign_media_batch_id')
            ->where('payload->editor', $payload['editor'])
            ->whereNull('payload->ad_id')
            ->where('client_uid', '!=', $payload['client_uid'])
            ->whereNotIn('status', ['published', 'cancelled'])
            ->lockForUpdate()
            ->get();

        foreach ($previous as $publication) {
            $publication->update(['status' => 'cancelled', 'error' => null]);
            CleanupPublication::dispatch($publication->id)->afterCommit();
        }
    }

    public function resume(MediaPublication $publication, string $itemId): array
    {
        return $this->locked($publication->id, function ($publication) use ($itemId) {
            $item = $publication->items()->whereKey($itemId)->firstOrFail();
            if(in_array($item->status, ['uploaded', 'processing', 'processed'], true)) {
                return ['status' => $item->status, 'generation' => $item->generation, 'upload' => null, 'completed_parts' => []];
            }
            $this->assertOpen($publication);
            $this->assertMayPublish($publication->user, $publication->payload);
            $upload = $item->upload;
            $parts = [];
            if($upload && Storage::disk($upload['disk'])->exists($upload['path'])) {
                return ['status' => 'uploaded', 'generation' => $item->generation, 'upload' => null, 'completed_parts' => []];
            }
            if($upload && ($upload['upload_type'] ?? '') === 'multipart') {
                try {
                    $parts = $this->r2->listMultipartUploadParts($upload['path'], $upload['upload_id'], $upload['disk']);
                } catch(S3Exception $e) {
                    if($e->getAwsErrorCode() !== 'NoSuchUpload') throw $e;
                    $upload = null;
                }
            }
            if(! $upload) {
                $file = [
                    'mime' => $item->mime, 'size' => $item->size,
                    'extension' => pathinfo($item->name, PATHINFO_EXTENSION) ?: ($item->type === 'video' ? 'mp4' : 'jpg'),
                ];
                $upload = $publication->kind === 'ad_creative'
                    ? $this->r2->createScopedObjectUpload($file, 'ad_creative')
                    : $this->r2->createVideoUpload($file);
                $upload['content_type'] = $item->mime;
                $upload['created_at'] = now()->toIso8601String();
                $item->generation++;
            } else {
                $upload = $this->r2->refreshPublicationUpload($upload);
            }
            $upload['upload_concurrency'] = $this->r2->publicationUploadConcurrency();
            $upload['raw_fallback_max_bytes'] = $upload['part_fallback_max_bytes'] = 0;
            $item->forceFill(['upload' => $upload, 'status' => 'uploading'])->save();
            return [
                'status' => $item->status, 'generation' => $item->generation, 'upload' => $upload,
                'completed_parts' => array_map(fn($part) => ['part_number' => $part['PartNumber'], 'etag' => $part['ETag']], $parts),
            ];
        });
    }

    public function complete(MediaPublication $publication, string $itemId, int $generation, array $parts): MediaPublication
    {
        return $this->locked($publication->id, function ($publication) use ($itemId, $generation, $parts) {
            $item = $publication->items()->whereKey($itemId)->firstOrFail();
            abort_unless($item->generation === $generation && $generation > 0, 409, 'Upload generation has changed. Resume the current upload.');
            abort_if($publication->status === 'cancelled', 409, 'Publication was cancelled.');
            if(in_array($item->status, ['uploaded', 'processing', 'processed'], true)) {
                if ($publication->kind === 'ad_creative') return $publication->load('items');
                return app(PublicationFinalizer::class)->finalize($publication->id) ?? $publication->load('items');
            }
            $this->assertOpen($publication);
            $upload = $item->upload;
            abort_unless($upload, 422, 'No upload session exists.');
            if(($upload['upload_type'] ?? '') === 'multipart'
                && ($publication->kind !== 'ad_creative' || ! Storage::disk($upload['disk'])->exists($upload['path']))) {
                $this->r2->completeMultipartUpload($upload['path'], $upload['upload_id'], $parts, $upload['disk'], count($upload['parts']));
            }
            $disk = Storage::disk($upload['disk']);
            abort_unless($disk->exists($upload['path']) && (int) $disk->size($upload['path']) === $item->size, 422, 'Uploaded bytes do not match the selected file.');
            $item->update(['status' => 'uploaded', 'progress' => 100, 'dispatched_at' => now(), 'queued_at' => now()]);
            $publication->update(['status' => 'processing', 'error' => null]);
            if ($publication->kind === 'ad_creative') {
                ProcessAdCreative::dispatch($publication->id, $generation, $publication->campaign_media_batch_id !== null, $item->type)->afterCommit();

                return $publication->load('items');
            }

            // Multi-item posts cannot use the synchronous single-file fast
            // path. Queue each verified item immediately so the publication
            // does not remain in "publishing" until the stale-job reconciler
            // eventually notices it several minutes later.
            if ($publication->items()->count() > 1) {
                ProcessPublicationItem::dispatch($item->id, $item->generation)->afterCommit();

                return $publication->load('items');
            }

            Log::info('media_publication.upload_verified', [
                'publication_id' => $publication->id,
                'item_id' => $item->id,
                'kind' => $publication->kind,
                'type' => $item->type,
                'bytes' => (int) $item->size,
                'generation' => (int) $item->generation,
            ]);
            // Completion verifies the R2 object and promotes it with a storage-side
            // copy. User media bytes never enter a VPS worker for processing.
            return app(PublicationFinalizer::class)->finalize($publication->id) ?? $publication->load('items');
        });
    }

    public function retry(MediaPublication $publication): MediaPublication
    {
        return Cache::lock('media-publications:admission', 15)->block(5, function () use ($publication) {
            return $this->locked($publication->id, function ($publication) {
                abort_if($publication->terminal(), 409, 'This publication cannot be retried.');
                abort_if($publication->error === InvalidChatAttachment::MESSAGE, 422, 'Select a new attachment in the correct format.');
                $this->assertMayPublish($publication->user, $publication->payload);
                if($publication->status === 'failed' || $publication->expires_at->isPast()) {
                    $this->assertCapacity($publication->user, $publication->has_video, $publication->id);
                }
                foreach($publication->items as $item) {
                    if($item->status === 'processed') continue;
                    if($item->status === 'processing') continue;
                    $exists = $item->upload && Storage::disk($item->upload['disk'])->exists($item->upload['path']);
                    $item->update(['status' => $exists ? 'uploaded' : 'pending', 'dispatched_at' => $exists ? now() : null,
                        'queued_at' => $exists ? ($item->queued_at ?? now()) : null]);
                }
                $publication->update(['status' => 'uploading', 'error' => null, 'expires_at' => now()->addHours(72)]);
                return app(PublicationFinalizer::class)->finalize($publication->id) ?? $publication->load('items');
            });
        });
    }

    public function cancel(MediaPublication $publication): MediaPublication
    {
        return $this->locked($publication->id, function ($publication) {
            abort_if($publication->status === 'published', 409, 'Delete the published item through its normal delete action.');
            $publication->update(['status' => 'cancelled', 'error' => null]);
            CleanupPublication::dispatch($publication->id)->afterCommit();
            return $publication->load('items');
        });
    }

    public function cancelStagedCreative(User $user, string $editor, string $clientUid): ?MediaPublication
    {
        return Cache::lock('media-publications:admission', 15)->block(5, function () use ($user, $editor, $clientUid) {
            return DB::transaction(function () use ($user, $editor, $clientUid) {
                $publication = MediaPublication::query()
                    ->where('user_id', $user->id)
                    ->where('kind', 'ad_creative')
                    ->whereNull('campaign_media_batch_id')
                    ->where('payload->editor', $editor)
                    ->where('client_uid', $clientUid)
                    ->lockForUpdate()
                    ->with('items')
                    ->first();

                if (! $publication) {
                    return null;
                }

                abort_if(data_get($publication->payload, 'ad_id') !== null, 409, 'This creative is already attached to a campaign.');
                abort_if($publication->status === 'published', 409, 'This creative has already been published.');

                if ($publication->status !== 'cancelled') {
                    $publication->update(['status' => 'cancelled', 'error' => null]);
                    CleanupPublication::dispatch($publication->id)->afterCommit();
                }

                return $publication->fresh('items');
            }, 3);
        });
    }

    public function locked(string $id, callable $callback): mixed
    {
        return DB::transaction(fn() => $callback(MediaPublication::whereKey($id)->lockForUpdate()->firstOrFail()), 3);
    }

    private function assertOpen(MediaPublication $publication): void
    {
        abort_if($publication->terminal(), 409, 'Publication is already finished.');
        abort_if($publication->expires_at->isPast(), 410, 'This upload has expired. Retry the publication.');
    }
}
