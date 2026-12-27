<?php

namespace App\Services;

use App\DTOs\GoogleDriveImageSyncResultDTO;
use App\Exceptions\GoogleDriveAuthenticationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class GoogleDriveImageSyncService
{
    public function __construct(
        private GoogleDriveService $googleDriveService,
        private DriveSyncIndex $index = new DriveSyncIndex,
    ) {}

    public function sync(bool $full = false): GoogleDriveImageSyncResultDTO
    {
        $scanned = $uploaded = $skipped = 0;
        $failures = [];
        $disk = Storage::disk('public');

        foreach ($this->index->due($full) as $file) {
            $scanned++;
            $path = $file->path;
            try {
                if (! $disk->fileExists($path)) {
                    // Never delete the remote backup when a local file disappears.
                    $this->index->complete($file, $file->signature ?? '');
                    $skipped++;
                    continue;
                }

                $signature = $disk->size($path).':'.$disk->lastModified($path);
                $changed = $file->signature !== null && $file->signature !== $signature;
                if (! $changed && $this->googleDriveService->exists($path)) {
                    $skipped++;
                } elseif ($this->googleDriveService->uploadPublicFile($path, $path)) {
                    $uploaded++;
                } else {
                    throw new \RuntimeException('Upload returned false.');
                }

                $this->index->complete($file, $signature);
            } catch (\Throwable $exception) {
                GoogleDriveAuthenticationException::check($exception);
                $failures[$path] = $exception->getMessage();
                Log::warning('Google Drive image sync failed for local file.', [
                    'path' => $path,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return new GoogleDriveImageSyncResultDTO($scanned, $uploaded, $skipped, $failures);
    }
}
