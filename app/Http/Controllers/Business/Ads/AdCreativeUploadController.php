<?php

namespace App\Http\Controllers\Business\Ads;

use App\Enums\Ad\AdStatus;
use App\Http\Controllers\Controller;
use App\Jobs\Media\ProcessAdCreative;
use App\Models\Ad;
use App\Models\MediaPublication;
use App\Services\Ad\AdCreativeTransfer;
use App\Services\Media\Publication\PublicationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AdCreativeUploadController extends Controller
{
    public const EXTENSIONS = [
        'video/mp4' => ['mp4', 'm4v'], 'video/quicktime' => ['mov'], 'video/webm' => ['webm'],
        'video/avi' => ['avi'], 'video/x-msvideo' => ['avi'], 'video/mpeg' => ['mpeg', 'mpg'],
        'video/x-matroska' => ['mkv'], 'video/x-m4v' => ['m4v'],
        'video/3gpp' => ['3gp'], 'video/3gpp2' => ['3g2'],
        'image/jpeg' => ['jpg', 'jpeg'], 'image/png' => ['png'], 'image/webp' => ['webp'],
    ];

    public function __construct(private AdCreativeTransfer $transfer, private PublicationService $publications) {}

    public function status(Request $request, string $adId)
    {
        if (Str::isUuid($adId)) {
            $state = $this->transfer->uploadStatus($this->transfer->staged($adId, $request->query('client_uid')));
        } else {
            $ad = $this->owned((int) $adId);
            $id = $request->validate(['id' => ['nullable', 'uuid']])['id'] ?? null;
            $state = $id ? $this->transfer->uploadStatus($this->transfer->attached($ad, $id), $ad) : $this->transfer->status($ad);
        }

        return response()->json($state)->header('Cache-Control', 'private, no-store');
    }

    public function start(Request $request, string $adId)
    {
        $file = $request->validate(self::fileRules() + [
            'replaces' => ['nullable', 'uuid'], 'append' => ['sometimes', 'boolean'],
        ]);
        self::validateFile($file);
        if (Str::isUuid($adId)) {
            $append = $file['append'] ?? false;
            unset($file['replaces'], $file['append']);
            $upload = $this->publications->create($request->user(), [
                'kind' => 'ad_creative', 'client_uid' => $file['client_uid'], 'editor' => $adId, 'items' => [$file],
            ] + ($append ? ['append' => true] : []));
            abort_if($upload->terminal(), 409);

            return response()->json($this->transfer->uploadStatus($upload));
        }

        return $this->startForDraft($request, $adId, $file);
    }

    public static function fileRules(): array
    {
        return [
            'client_uid' => ['required', 'uuid'], 'type' => ['required', Rule::in(['image', 'video'])],
            'name' => ['required', 'string', 'max:255'], 'mime' => ['required', Rule::in(array_keys(self::EXTENSIONS))],
            'size' => ['required', 'integer', 'min:1'],
            'duration_seconds' => ['nullable', 'numeric', 'gt:0', 'max:'.config('ads.ad.validation.video.max_duration_seconds', 30)],
            'file_identity' => ['nullable', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
        ];
    }

    public static function validateFile(array $file): void
    {
        $limit = $file['type'] === 'video' ? (int) config('media.uploads.video.max_bytes') : AdCreativeTransfer::imageLimit();
        if ($file['size'] > $limit || ! str_starts_with($file['mime'], $file['type'].'/')
            || ! in_array(strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)), self::EXTENSIONS[$file['mime']], true)) {
            throw ValidationException::withMessages(['creative' => __('business/ads.builder.invalid_media')]);
        }
    }

    private function startForDraft(Request $request, string $adId, array $file)
    {
        $state = DB::transaction(function () use ($adId, $file, $request) {
            $ad = $this->owned($adId, true);
            abort_unless($ad->status === AdStatus::DRAFT && ! $ad->creative_submitted_at, 409);
            $replaces = $file['replaces'] ?? null;
            unset($file['replaces'], $file['append']);
            $current = $this->transfer->current($ad);
            abort_unless($ad->creative_upload_id === $replaces || $current?->client_uid === $file['client_uid'], 409);
            $upload = $this->publications->create($request->user(), [
                'kind' => 'ad_creative', 'client_uid' => $file['client_uid'], 'ad_id' => $ad->id, 'items' => [$file],
            ]);
            abort_if($upload->terminal(), 409);
            if ($ad->creative_upload_id !== $upload->id) {
                abort_unless($ad->creative_upload_id === $replaces, 409);
                $this->transfer->cancel($ad);
                $ad->update(['creative_upload_id' => $upload->id]);
            }

            return $this->transfer->status($ad);
        });

        return response()->json($state);
    }

    public function resume(Request $request, string $adId)
    {
        $upload = $this->checkedUpload($request, $adId);
        $this->publications->admitCampaignTransfer($upload);

        return response()->json($this->publications->resume($upload, $upload->items->first()->id));
    }

    public function complete(Request $request, string $adId)
    {
        $data = $request->validate(self::completionRules());
        $upload = $this->checkedUpload($request, $adId);
        $this->publications->complete($upload, $upload->items->first()->id, $data['generation'], $data['parts']);

        return Str::isUuid($adId) || data_get($upload->payload, 'append')
            ? response()->json($this->transfer->uploadStatus($upload->fresh()))
            : $this->status($request, $adId);
    }

    public static function completionRules(): array
    {
        return [
            'generation' => ['required', 'integer', 'min:1'],
            'parts' => ['present', 'array', 'max:10000'],
            'parts.*.part_number' => ['required', 'integer', 'min:1', 'max:10000', 'distinct'],
            'parts.*.etag' => ['required', 'string', 'max:128'],
        ];
    }

    public function retry(Request $request, string $adId)
    {
        $upload = $this->checkedUpload($request, $adId);
        $this->retryProcessing($upload);

        return Str::isUuid($adId) || data_get($upload->payload, 'append')
            ? response()->json($this->transfer->uploadStatus($upload->fresh()))
            : $this->status($request, $adId);
    }

    public function retryProcessing(MediaPublication $upload): void
    {
        $this->publications->locked($upload->id, function ($upload) {
            if (in_array($upload->status, ['processing', 'ready'], true)) return;
            abort_unless($upload->status === 'failed' && $upload->error === 'processing_failed', 409);
            $item = $upload->items()->firstOrFail();
            $item->update(['status' => 'uploaded', 'generation' => $item->generation + 1, 'dispatched_at' => now()]);
            $upload->update(['status' => 'processing', 'error' => null, 'expires_at' => now()->addHours(72)]);
            ProcessAdCreative::dispatch($upload->id, $item->generation, $upload->campaign_media_batch_id !== null, $item->type)->afterCommit();
        });
    }

    public function remove(Request $request, int $adId)
    {
        $id = $request->validate(['id' => ['required', 'uuid']])['id'];
        $state = DB::transaction(function () use ($id, $adId) {
            $ad = $this->owned($adId, true);
            abort_unless($ad->status === AdStatus::DRAFT && ! $ad->creative_submitted_at, 409);
            if ($ad->creative_manifest !== null) {
                app(\App\Services\Ad\CampaignCreativeList::class)->removeUpload($ad, $id);
            } else {
                abort_unless($ad->creative_upload_id === $id || $ad->creative_upload_id === null, 409);
                if ($ad->creative_upload_id === $id) $this->transfer->cancel($ad);
            }

            return $this->transfer->status($ad);
        });

        return response()->json($state);
    }

    public function removeStaged(Request $request, string $editor)
    {
        $clientUid = $request->validate(['client_uid' => ['required', 'uuid']])['client_uid'];
        $this->publications->cancelStagedCreative($request->user(), $editor, $clientUid);

        return response()->json(['cancelled' => true, 'client_uid' => $clientUid]);
    }

    private function owned(int $adId, bool $lock = false): Ad
    {
        $ad = Ad::where('user_id', me()->id)->whereNull('draft_deleted_at')->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($adId);
        if ($ad->campaignRevision) {
            abort_unless(config('ads.campaign_revisions_enabled') && $ad->campaignRevision->state === 'draft', 409);
        }

        return $ad;
    }

    private function checkedUpload(Request $request, string $adId)
    {
        $id = $request->validate(['id' => ['required', 'uuid']])['id'];
        if (Str::isUuid($adId)) {
            $upload = $this->transfer->staged($adId, $request->query('client_uid'));
            abort_unless($upload?->id === $id && ! $upload->terminal(), 409);

            return $upload;
        }

        $ad = $this->owned((int) $adId);
        abort_unless($ad->status === AdStatus::DRAFT, 409);
        $upload = $this->transfer->attached($ad, $id);
        abort_unless($upload && ! $upload->terminal(), 409);

        return $upload;
    }
}
