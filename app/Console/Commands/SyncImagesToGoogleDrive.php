<?php

namespace App\Console\Commands;

use App\Exceptions\GoogleDriveAuthenticationException;
use App\Services\GoogleDriveImageSyncService;
use Illuminate\Console\Command;

class SyncImagesToGoogleDrive extends Command
{
    protected $signature = 'images:sync-google-drive {--full : Recheck all local site files}';

    protected $description = 'Sync local receipt and expense item images to Google Drive.';

    public function handle(GoogleDriveImageSyncService $syncService): int
    {
        try {
            $result = $syncService->sync((bool) $this->option('full'));
        } catch (GoogleDriveAuthenticationException $error) {
            $this->error($error->getMessage());
            report($error);

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Scanned %d image(s): uploaded %d, skipped %d, failed %d.',
            $result->scanned,
            $result->uploaded,
            $result->skipped,
            count($result->failures),
        ));

        return $result->hasFailures() ? self::FAILURE : self::SUCCESS;
    }
}
