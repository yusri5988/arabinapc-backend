<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class DriveSyncIndex
{
    private const ROOTS = ['receipts', 'expense-items'];

    public static function enqueue(string $path): void
    {
        if (! self::eligible($path)) {
            return;
        }

        // A failed tracking write must not break an upload. Weekly discovery
        // also finds files added outside the application.
        try {
            DB::table('drive_sync_files')->upsert(
                [['path' => $path, 'pending' => true, 'revision' => 1]],
                ['path'],
                [
                    'pending',
                    'revision' => DB::raw('revision + 1'),
                    // Even same-size replacements in the same second need a fresh upload.
                    'signature' => DB::raw("CASE WHEN verified_at IS NULL THEN signature ELSE '' END"),
                ],
            );
        } catch (\Throwable $error) {
            report($error);
        }
    }

    private static function eligible(string $path): bool
    {
        $parts = explode('/', $path, 3);

        return count($parts) === 3 && in_array($parts[0], self::ROOTS, true)
            && $parts[1] !== '' && $parts[2] !== '';
    }

    public function discover(): void
    {
        foreach (self::ROOTS as $root) {
            $rows = [];
            foreach (Storage::disk('public')->getDriver()->listContents($root, true) as $file) {
                if (! $file->isFile() || ! self::eligible($file->path())) {
                    continue;
                }

                $rows[] = ['path' => $file->path()];
                if (count($rows) === 200) {
                    DB::table('drive_sync_files')->insertOrIgnore($rows);
                    $rows = [];
                }
            }
            if ($rows) {
                DB::table('drive_sync_files')->insertOrIgnore($rows);
            }
        }
    }

    public function due(bool $full): iterable
    {
        $key = 'drive:discovery:'.hash('sha256', json_encode([
            config('filesystems.disks.google.clientId'), config('filesystems.disks.google.folderId'),
            config('filesystems.disks.google.refreshToken'),
        ]));
        if ($full || ! Cache::has($key)) {
            $this->discover();
            DB::table('drive_sync_files')->update(['pending' => true]);
            Cache::put($key, true, now()->startOfDay()->addWeek());
        }

        return DB::table('drive_sync_files')->where('pending', true)->lazyById(100);
    }

    public function complete(object $file, string $signature): void
    {
        // A simultaneous re-upload must remain pending.
        DB::table('drive_sync_files')->where('id', $file->id)->where('revision', $file->revision)
            ->update(['signature' => $signature, 'pending' => false, 'verified_at' => now()]);
    }
}
