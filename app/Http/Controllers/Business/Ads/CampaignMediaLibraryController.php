<?php

namespace App\Http\Controllers\Business\Ads;

use App\Http\Controllers\Controller;
use App\Models\CampaignMediaBatch;
use App\Models\MediaPublication;
use App\Services\Ad\AdCreativeTransfer;
use App\Services\Ad\CampaignCreativeList;
use App\Services\Media\Publication\PublicationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CampaignMediaLibraryController extends Controller
{
    public function __construct(
        private PublicationService $publications,
        private AdCreativeTransfer $transfer,
        private AdCreativeUploadController $creative,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->checkEnabled();
        $page = MediaPublication::query()->where('user_id', $request->user()->id)
            ->whereNotNull('campaign_library_media_id')->where('status', 'published')
            ->with(['items', 'campaignLibraryMedia'])->orderByDesc('published_at')->orderByDesc('id')->cursorPaginate(25);

        return $this->json([
            'items' => $page->getCollection()->map($this->item(...))->values(),
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }

    public function batches(Request $request): JsonResponse
    {
        $this->checkEnabled();
        $page = CampaignMediaBatch::where('user_id', $request->user()->id)
            ->withCount('uploads')->orderByDesc('id')->cursorPaginate(25);

        return $this->json([
            'batches' => $page->getCollection()->map(fn ($batch) => [
                'id' => $batch->token, 'state' => $batch->state, 'total' => $batch->uploads_count,
                'created_at' => $batch->created_at->toIso8601String(),
            ])->values(),
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }

    public function create(Request $request): JsonResponse
    {
        $this->checkEnabled();
        abort_unless($this->publications->enabled($request->user()), 503);
        $this->publications->assertMayPublish($request->user(), ['kind' => 'ad_creative']);
        $token = $request->validate(['id' => ['required', 'uuid']])['id'];
        $batch = CampaignMediaBatch::firstOrCreate(['token' => $token], ['user_id' => $request->user()->id]);
        abort_unless((int) $batch->user_id === (int) $request->user()->id, 404);

        return $this->json(['id' => $batch->token, 'state' => $batch->state]);
    }

    public function show(Request $request, string $token): JsonResponse
    {
        $batch = $this->batch($request, $token);
        $page = $batch->uploads()
            ->when($request->boolean('transferable'), fn ($query) => $query->whereIn('status', ['uploading', 'queued']))
            ->with(['items', 'campaignLibraryMedia'])->orderBy('created_at')->orderBy('id')->cursorPaginate(25);

        return $this->json([
            'id' => $batch->token, 'state' => $batch->state,
            'counts' => $batch->uploads()->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status'),
            'items' => $page->getCollection()->map($this->item(...))->values(),
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }

    public function register(Request $request, string $token): JsonResponse
    {
        $batch = $this->batch($request, $token);
        $rules = ['files' => ['required', 'array', 'list', 'max:'.CampaignMediaBatch::REGISTRATION_SIZE]];
        foreach (AdCreativeUploadController::fileRules() as $key => $fileRules) $rules['files.*.'.$key] = $fileRules;
        $rules['files.*.client_uid'][] = 'distinct';
        $files = $request->validate($rules)['files'];
        foreach ($files as $file) {
            AdCreativeUploadController::validateFile($file);
            abort_if($file['type'] === 'video' && $file['size'] > ((int) config('ads.ad.validation.video.max', 51200) * 1024),
                422, __('This file exceeds the campaign video limit.'));
        }

        $items = DB::transaction(function () use ($request, $batch, $files) {
            $batch = CampaignMediaBatch::lockForUpdate()->findOrFail($batch->id);
            abort_unless($batch->state === 'open', 409);
            $known = $batch->uploads()->whereIn('client_uid', array_column($files, 'client_uid'))->count();
            abort_if($batch->uploads()->count() + count($files) - $known > CampaignMediaBatch::MAX_ITEMS, 422,
                __('A batch supports up to 1,000 files.'));

            return collect($files)->map(fn ($file) => $this->item($this->publications->create($request->user(), [
                'kind' => 'ad_creative', 'client_uid' => $file['client_uid'], 'editor' => $batch->token,
                'campaign_media_batch_id' => $batch->id, 'items' => [$file], 'append' => true,
            ])))->values();
        }, 3);

        return $this->json(['items' => $items]);
    }

    public function update(Request $request, string $token): JsonResponse
    {
        $batch = $this->batch($request, $token);
        $state = $request->validate(['state' => ['required', 'in:open,paused,cancelled']])['state'];
        DB::transaction(function () use ($batch, $state) {
            $batch = CampaignMediaBatch::lockForUpdate()->findOrFail($batch->id);
            abort_if($batch->state === 'cancelled' && $state !== 'cancelled', 409);
            $batch->update(['state' => $state]);
            if ($state === 'cancelled') {
                // Reconciliation clears incomplete objects. Ready assets stay in the library.
                $batch->uploads()->whereNotIn('status', ['published', 'cancelled'])->update(['status' => 'cancelled']);
                DB::table('media_publication_items')->whereNull('upload')->whereNull('output')
                    ->whereIn('publication_id', $batch->uploads()->where('status', 'cancelled')->select('id'))
                    ->update(['original_deleted_at' => now(), 'outputs_deleted_at' => now()]);
            }
        }, 3);

        return $this->json(['state' => $state]);
    }

    public function transfer(Request $request, string $token, string $id, string $action): JsonResponse
    {
        $batch = $this->batch($request, $token);
        $upload = $batch->uploads()->with(['items', 'campaignLibraryMedia'])->findOrFail($id);
        if ($action === 'status') return $this->json($this->item($upload));
        if ($upload->status === 'published' && $action === 'complete') return $this->json($this->item($upload));
        abort_unless($batch->state === 'open' && ! $upload->terminal(), 409);

        if ($action === 'resume') {
            $this->publications->admitCampaignTransfer($upload);

            return $this->json($this->publications->resume($upload, $upload->items->first()->id));
        }
        if ($action === 'complete') {
            $data = $request->validate(AdCreativeUploadController::completionRules());
            $this->publications->complete($upload, $upload->items->first()->id, $data['generation'], $data['parts']);
        }
        if ($action === 'retry') $this->creative->retryProcessing($upload);

        return $this->json($this->item($upload->fresh(['items', 'campaignLibraryMedia'])));
    }

    private function batch(Request $request, string $token): CampaignMediaBatch
    {
        $this->checkEnabled();

        return CampaignMediaBatch::where('user_id', $request->user()->id)->where('token', $token)->firstOrFail();
    }

    private function checkEnabled(): void
    {
        abort_unless(config('ads.campaign_media_library'), 404);
    }

    private function item(MediaPublication $upload): array
    {
        $state = $this->transfer->uploadStatus($upload);
        if ($media = $upload->campaignLibraryMedia) {
            $state['asset'] = CampaignCreativeList::presentation($media);
            $state['status'] = 'ready';
        }

        return $state;
    }

    private function json(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }
}
