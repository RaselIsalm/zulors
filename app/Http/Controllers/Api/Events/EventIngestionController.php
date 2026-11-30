<?php

namespace App\Http\Controllers\Api\Events;

use App\Http\Controllers\Controller;
use App\Services\Events\EventIngestionService;
use App\Traits\Http\Api\SupportsApiResponses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class EventIngestionController extends Controller
{
    use SupportsApiResponses;

    public function store(Request $request, EventIngestionService $service)
    {
        $startedAt = hrtime(true);
        $validated = $request->validate([
            'events' => ['required', 'array', 'min:1', 'max:50'],
            'events.*' => ['required', 'array'],
            'events.*.event_id' => ['required', 'uuid'],
            'events.*.idempotency_key' => ['required', 'string', 'min:8', 'max:128'],
            'events.*.event_name' => ['required', 'string', 'in:'.implode(',', EventIngestionService::EVENT_NAMES)],
            'events.*.object_type' => ['required', 'string', 'max:32'],
            'events.*.object_id' => ['required', 'string', 'max:128'],
            'events.*.surface' => ['required', 'string', 'max:32'],
            'events.*.session_id' => ['nullable', 'string', 'max:128'],
            'events.*.occurred_at' => ['nullable', 'date'],
            'events.*.client_event_time' => ['nullable', 'date'],
            'events.*.payload_version' => ['nullable', 'integer', 'min:1', 'max:255'],
            'events.*.model_version' => ['nullable', 'string', 'max:64'],
            'events.*.experiment_id' => ['nullable', 'string', 'max:64'],
            'events.*.consent_state' => ['nullable', 'string', 'in:granted,unknown,denied'],
            'events.*.metadata' => ['nullable', 'array'],
        ]);

        $result = $service->ingest($request->user(), $validated['events']);
        $durationMs = round((hrtime(true) - $startedAt) / 1_000_000, 3);

        Log::channel('performance')->info('event_ingestion_request', [
            'duration_ms' => $durationMs,
            'batch_size' => count($validated['events']),
            'accepted' => count($result['accepted']),
            'duplicates' => count($result['duplicates']),
            'rejected' => count($result['rejected']),
        ]);

        return $this->responseSuccess(['data' => $result])
            ->withHeaders(['Server-Timing' => 'event-ingest;dur='.$durationMs]);
    }
}
