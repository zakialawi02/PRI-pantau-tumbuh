<?php

namespace App\Services;

use App\Models\ImageryData;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ImageryCleanupService
{
    public function __construct(private GeoServerService $geoServerService)
    {
    }

    /** Return the files still pending deletion after removing the publications. */
    public function cleanup(ImageryData $imagery, bool $resetLockedFiles = false): array
    {
        $this->geoServerService->removeImageryPublication(
            $imagery->geoserver_layer_name,
            $imagery->geoserver_store_name
        );
        $this->geoServerService->removeImageryPublication(
            $imagery->processed_geoserver_layer_name,
            $imagery->processed_geoserver_store_name
        );

        $remaining = $this->deleteRasterFiles($imagery);

        $hasPublication = $imagery->geoserver_store_name || $imagery->geoserver_layer_name ||
            $imagery->processed_geoserver_store_name || $imagery->processed_geoserver_layer_name;

        if ($remaining && $resetLockedFiles && $hasPublication && PHP_OS_FAMILY === 'Windows') {
            // GeoServer can retain raster handles after its store has been deleted.
            try {
                $this->geoServerService->resetResourceCache();
            } catch (\Throwable $exception) {
                Log::warning('Unable to reset the GeoServer resource cache during imagery cleanup.', [
                    'imagery_id' => $imagery->id,
                    'error' => $exception->getMessage(),
                ]);
            }
            $remaining = $this->deleteFiles($remaining);
        }

        return $remaining;
    }

    public function deleteRasterFiles(ImageryData $imagery): array
    {
        $paths = array_unique(array_filter([
            self::resolveStoragePath($imagery->path),
            self::resolveStoragePath($imagery->processed_path),
        ]));
        $files = [];
        foreach ($paths as $path) {
            $files = array_merge($files, [$path, $path . '.aux.xml', $path . '.ovr', $path . '.msk']);
        }

        return $this->deleteFiles($files);
    }

    private function deleteFiles(array $files): array
    {
        $remaining = [];
        foreach ($files as $file) {
            clearstatcache(true, $file);
            if (File::exists($file)) {
                File::delete($file);
                clearstatcache(true, $file);
                if (File::exists($file)) {
                    $remaining[] = $file;
                }
            }
        }

        return $remaining;
    }

    public static function resolveStoragePath(?string $relativePath): ?string
    {
        if (empty($relativePath)) {
            return null;
        }

        $normalized = ltrim($relativePath, '/');
        if (Str::startsWith($normalized, 'storage/')) {
            $normalized = 'public/' . Str::after($normalized, 'storage/');
        }

        return storage_path('app/' . $normalized);
    }
}
