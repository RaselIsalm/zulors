<?php

namespace App\Jobs\Media;

use App\Models\Media;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

class CleanupMarketplaceImage implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;
    public int $backoff = 120;

    public function __construct(public string $disk, public string $path, public bool $directory = false)
    {
        $this->onConnection(config('media.queue_connection'));
        $this->onQueue(config('media.queues.cleanup'));
    }

    public function handle(): void
    {
        $path = $this->directory ? rtrim($this->path, '/').'/%' : $this->path;
        $operator = $this->directory ? 'like' : '=';
        $referenced = Media::query()->where(function ($query) use ($operator, $path) {
            $query->where(fn ($q) => $q->where('disk', $this->disk)->where('source_path', $operator, $path))
                ->orWhere(fn ($q) => $q->where('thumbnail_disk', $this->disk)->where('thumbnail_path', $operator, $path));
        })->exists();
        if ($referenced) {
            return;
        }

        $storage = Storage::disk($this->disk);
        $deleted = $this->directory ? $storage->deleteDirectory($this->path) : $storage->delete($this->path);
        if (! $deleted) {
            throw new \RuntimeException('Marketplace image cleanup failed.');
        }
    }
}
