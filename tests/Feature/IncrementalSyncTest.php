<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use App\Services\DriveSyncIndex;
use App\Services\GoogleDriveImageSyncService;
use App\Services\GoogleSheetsService;
use App\Services\GoogleSheetsTransactionSyncService;
use App\Services\TransactionSheetRowMapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class IncrementalSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_drive_queues_replacements_and_reconciles_missing_backups_weekly(): void
    {
        $local = Storage::fake('public');
        $remote = Storage::fake('google');
        $path = 'expense-items/SITE1/photo.jpg';
        $local->put($path, 'one');
        $sync = app(GoogleDriveImageSyncService::class);
        $this->assertSame(1, $sync->sync()->uploaded);
        $this->assertSame(0, $sync->sync()->scanned);

        $local->put($path, 'two');
        DriveSyncIndex::enqueue($path);
        $this->assertSame(1, $sync->sync()->uploaded);
        $this->assertSame('two', $remote->get($path));
        $remote->delete($path);
        $this->assertSame(0, $sync->sync()->scanned);
        $this->travel(7)->days();
        $this->assertSame(1, $sync->sync()->uploaded);
        $remote->assertExists($path);
    }

    public function test_sheets_skips_idle_runs_and_preserves_unaffected_rows(): void
    {
        config(['services.google_sheets.enabled' => true]);
        $mapper = app(TransactionSheetRowMapper::class);
        $sheet = new class extends GoogleSheetsService
        {
            public int $reads = 0;
            public array $rows = [];

            public function read(string $range): array
            {
                $this->reads++;

                return $this->rows;
            }

            public function appendRows(string $tabName, array $rows): void
            {
                foreach ($rows as $row) {
                    $row[14] = ltrim($row[14], "'");
                    $this->rows[] = $row;
                }
            }

            public function updateRanges(array $updates): void
            {
                foreach ($updates as $update) {
                    preg_match('/!([A-Z])(\d+)/', $update['range'], $match);
                    foreach ($update['values'][0] as $index => $value) {
                        $this->rows[$match[2] - 1][ord($match[1]) - 65 + $index] = $value;
                    }
                }
            }
        };
        $sheet->rows[] = $mapper->headers();
        $sync = new GoogleSheetsTransactionSyncService($sheet, $mapper);
        $first = User::factory()->supervisor()->create();
        $second = User::factory()->supervisor()->create();
        $create = fn ($user, $type, $amount) => Transaction::create([
            'user_id' => $user->id, 'type' => $type, 'amount' => $amount,
            'date' => '2026-01-01', 'site_id' => '001',
        ]);
        $topup = $create($first, 'topup', 100);
        $create($first, 'expense', 12);
        $create($second, 'topup', 50);
        $this->assertSame(3, $sync->sync()['appended']);
        $this->assertSame(0, $sync->sync()['scanned']);
        $this->assertSame(1, $sheet->reads);
        $topup->update(['amount' => 200]);
        $this->assertSame(2, $sync->sync()['scanned']);
        $this->assertSame(188.0, $sheet->rows[2][9]);
        $topup->delete();
        $this->assertSame(1, $sync->sync()['marked_deleted']);
        $this->assertSame('Deleted', $sheet->rows[1][18]);
        $this->assertSame('', $sheet->rows[1][9]);
        $this->assertSame(-12.0, $sheet->rows[2][9]);
        $this->assertSame('Synced', $sheet->rows[3][18]);
        $this->travel(1)->day();
        $this->assertSame(2, $sync->sync()['scanned']);
    }
}
