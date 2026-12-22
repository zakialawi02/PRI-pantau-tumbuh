<?php

namespace App\Jobs;

use App\Models\ImageryData;
use App\Services\ImageryCleanupService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class DeleteImageryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 0;

    public array $backoff = [30, 60, 300];

    public function __construct(public string $imageryId)
    {
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->imageryId))->releaseAfter(30)->expireAfter(600)];
    }

    public function handle(ImageryCleanupService $cleanup): void
    {
        $imagery = ImageryData::onlyTrashed()->find($this->imageryId);
        if (!$imagery) {
            return;
        }

        // Publication removal succeeded before the deletion was queued.
        // Retrying the filesystem alone also works when GeoServer is offline.
        $remaining = $cleanup->deleteRasterFiles($imagery);
        if ($remaining) {
            Log::info('Imagery deletion deferred while files remain locked.', [
                'imagery_id' => $this->imageryId,
                'files' => $remaining,
            ]);
            $this->release(min(120, 30 * max(1, $this->attempts())));
            return;
        }

        if (!$imagery->forceDelete()) {
            throw new \RuntimeException('Unable to remove the imagery record after file cleanup.');
        }

        Log::info('Imagery cleanup completed.', ['imagery_id' => $this->imageryId]);
    }
}
