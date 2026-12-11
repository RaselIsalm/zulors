<?php

namespace App\Console\Commands;

use App\Jobs\Media\CleanupPublication;
use App\Jobs\Media\DeliverPublicationEvent;
use App\Jobs\Media\FinalizePublication;
use App\Jobs\Media\ProcessPublicationItem;
use App\Jobs\Media\ProcessAdCreative;
use App\Models\MediaPublication;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReconcileMediaPublications extends Command
{
    protected $signature = 'media:reconcile-publications {--limit=50}';
    protected $description = 'Recover publication dispatches and expire abandoned upload intents.';

    public function handle(): int
    {
        if(! Schema::hasTable('media_publications')) return self::SUCCESS;
        $publications = MediaPublication::where(function ($query) {
            $query->whereNotIn('status', ['published', 'cancelled'])
                ->orWhere(function ($published) {
                    $published->where('status', 'published')
                        ->where('has_video', true)
                        ->whereHas('items', fn($items) => $items->where('type', 'video')->whereIn('status', ['uploaded', 'processing']));
                });
        })
            ->where(fn($q) => $q->where('expires_at', '<=', now())->orWhere('status', '!=', 'failed'))
            ->whereNot(function ($q) {
                $q->where('kind', 'ad_creative')->where('status', 'ready')
                    ->whereExists(fn ($ads) => $ads->selectRaw('1')->from('ads')
                        ->where('ads.status', 'draft')->where(function ($attached) {
                            $attached->whereColumn('ads.creative_upload_id', 'media_publications.id')
                                ->orWhere(fn ($managed) => $managed->whereNotNull('ads.creative_manifest')
                                    ->whereColumn('ads.id', 'media_publications.payload->ad_id'));
                        }));
            })
            ->oldest('updated_at')->limit(max(1, min(200, (int) $this->option('limit'))))->get();
        foreach($publications as $publication) {
            DB::transaction(function () use ($publication) {
                $publication = MediaPublication::whereKey($publication->id)->lockForUpdate()->first();
                if($publication->status === 'cancelled') return;
                if($publication->status === 'published') {
                    $this->recoverLostItemDispatches($publication);
                    $publication->touch();
                    return;
                }
                if($publication->expires_at->isPast()) {
                    $publication->update(['status' => 'cancelled', 'error' => 'Upload expired. Start a new publication.']);
                    CleanupPublication::dispatch($publication->id)->afterCommit();
                    return;
                }
                if($publication->status === 'failed') return;
                $this->recoverLostItemDispatches($publication);
                if($publication->kind !== 'ad_creative' && $publication->items->every(fn($item) => $item->status === 'processed')) {
                    FinalizePublication::dispatch($publication->id)->afterCommit();
                }
                // Rotate bounded scans without resetting the immutable item queue age.
                $publication->touch();
            });
        }
        MediaPublication::whereIn('status', ['published', 'cancelled'])->where(function ($q) {
            $q->whereHas('items', fn($items) => $items->whereNull('original_deleted_at')->whereNotNull('upload'))
                ->orWhere(fn($cancelled) => $cancelled->where('status', 'cancelled')->whereHas('items', fn($items) => $items->whereNull('outputs_deleted_at')));
        })
            ->oldest('updated_at')->limit(50)->get()->each(function ($p) {
                CleanupPublication::dispatch($p->id);
                $p->touch();
            });
        DeliverPublicationEvent::dispatchPending(50);
        return self::SUCCESS;
    }

    private function recoverLostItemDispatches(MediaPublication $publication): void
    {
        foreach($publication->items as $item) {
            $staleAfter = match (true) {
                $item->status !== 'processing' => 300,
                $publication->kind === 'ad_creative' => 1920,
                default => (int) config('media.publications.timeout') + 120,
            };
            if(in_array($item->status, ['uploaded', 'processing'], true)
                && (! $item->dispatched_at || $item->dispatched_at->lt(now()->subSeconds($staleAfter)))) {
                $item->update(['dispatched_at' => now()]);
                if ($publication->kind === 'ad_creative') {
                    ProcessAdCreative::dispatch($publication->id, $item->generation, $publication->campaign_media_batch_id !== null, $item->type)->afterCommit();
                } else {
                    ProcessPublicationItem::dispatch($item->id, $item->generation)->afterCommit();
                }
            }
        }
    }
}
