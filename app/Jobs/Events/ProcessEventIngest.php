<?php

namespace App\Jobs\Events;

use App\Models\EventIngest;
use App\Services\Events\EventIngestionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProcessEventIngest implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $timeout = 30;

    public function __construct(public readonly int $ingestId)
    {
        $this->onConnection(config('queue.default'));
        $this->onQueue('default');
    }

    public function backoff(): array
    {
        return [5, 30, 120, 600];
    }

    public function handle(EventIngestionService $service): void
    {
        DB::table(\App\Database\Configs\Table::EVENT_INGESTS)
            ->where('id', $this->ingestId)
            ->whereIn('status', ['pending', 'processing'])
            ->increment('attempts', 1, ['status' => 'processing', 'updated_at' => now()]);

        $ingest = EventIngest::query()->find($this->ingestId);

        if ($ingest) {
            $service->process($ingest);
        }
    }

    public function failed(Throwable $exception): void
    {
        $ingest = EventIngest::query()->find($this->ingestId);

        if ($ingest) {
            app(EventIngestionService::class)->markDead($ingest, $exception);
        }
    }
}
