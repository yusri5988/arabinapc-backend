<?php

namespace App\Services;

use App\Models\Transaction;
use Illuminate\Support\Facades\Cache;

class GoogleSheetsTransactionSyncService
{
    private const DATE_COLUMN_INDICES = [2, 3];

    private const BALANCE_COLUMN_INDEX = 9;

    private const SITE_ID_INDEX = 14;

    private const SYNC_ID_INDEX = 17;

    private const SYNC_STATUS_INDEX = 18;

    public function __construct(
        private GoogleSheetsService $googleSheets,
        private TransactionSheetRowMapper $rowMapper,
    ) {}

    /**
     * @return array{scanned: int, appended: int, updated: int, skipped: int, marked_deleted: int}
     */
    public function sync(bool $full = false): array
    {
        $empty = [
            'scanned' => 0,
            'appended' => 0,
            'updated' => 0,
            'skipped' => 0,
            'marked_deleted' => 0,
        ];
        if (! config('services.google_sheets.enabled', true)) {
            return $empty;
        }

        $tabName = (string) config('services.google_sheets.tab_name', 'MainData-PC System');
        $maxRows = max(2, (int) config('services.google_sheets.max_rows', 5000));
        $key = 'sheets:checkpoint:'.hash('sha256', serialize([
            config('services.google_sheets.spreadsheet_id'), $tabName, $maxRows, config('app.api_url'),
        ]));
        $previous = Cache::get($key);
        $snapshot = (new SheetSyncChanges)->snapshot();
        $today = now()->toDateString();
        $full = $full || ($previous['date'] ?? null) !== $today;
        $old = $previous['users'] ?? [];
        $changed = $full ? $snapshot : array_diff_assoc($snapshot, $old);
        if (! $full && ! $changed && ! array_diff_key($old, $snapshot)) {
            return $empty;
        }

        $values = $this->googleSheets->read($this->googleSheets->a1Range($tabName, "A1:S{$maxRows}"));
        $this->validateHeaders($values[0] ?? []);
        if (count($values) >= $maxRows) {
            throw new \RuntimeException('Sheet reached the configured row limit. Increase GOOGLE_SHEETS_MAX_ROWS before syncing.');
        }
        $existingRows = $this->indexExistingRows($values);
        $rowCount = count($values);
        unset($values);

        // Recalculate each affected supervisor from the beginning, including
        // backdated edits. Keep unaffected IDs so their rows are never deleted.
        $unchanged = array_keys(array_diff_key($snapshot, $changed));
        $sourceIds = $unchanged
            ? array_fill_keys(Transaction::whereIn('user_id', $unchanged)->pluck('id')->all(), true)
            : [];
        $transactions = Transaction::with('user:id,name,department')
            ->whereIn('user_id', array_keys($changed))
            ->orderBy('date')->orderBy('id')->lazy(200);

        $runningBalances = [];
        $updates = [];
        $toAppend = [];
        $scanned = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($transactions as $transaction) {
            $scanned++;
            $userId = (int) $transaction->user_id;
            $amount = (float) $transaction->amount;
            $runningBalances[$userId] = round(
                ($runningBalances[$userId] ?? 0)
                + ($transaction->type === 'topup' ? $amount : -$amount),
                2,
            );

            $row = $this->rowMapper->map($transaction, $runningBalances[$userId]);
            $transactionId = (string) $transaction->id;
            $sourceIds[$transactionId] = true;

            if (! isset($existingRows[$transactionId])) {
                $toAppend[] = $this->forSheet($row);
                continue;
            }

            $rowNumber = $existingRows[$transactionId]['row'];
            $existingRow = $existingRows[$transactionId]['values'];

            if ($this->sameRow($existingRow, $row)) {
                $skipped++;
                continue;
            }

            $updates[] = [
                'range' => $this->googleSheets->a1Range($tabName, "A{$rowNumber}:S{$rowNumber}"),
                'values' => [$this->forSheet($row)],
            ];
            $updated++;
        }

        $markedDeleted = 0;
        foreach ($existingRows as $transactionId => $existing) {
            if (isset($sourceIds[$transactionId])) {
                continue;
            }

            $rowNumber = $existing['row'];
            $syncStatus = (string) ($existing['values'][self::SYNC_STATUS_INDEX] ?? '');
            $balance = trim((string) ($existing['values'][self::BALANCE_COLUMN_INDEX] ?? ''));

            // Deleted rows stay in the sheet for audit, but their old running balance is stale.
            // Also clean up rows that were marked Deleted by an earlier sync before this fix.
            if ($balance !== '') {
                $updates[] = [
                    'range' => $this->googleSheets->a1Range($tabName, "J{$rowNumber}"),
                    'values' => [['']],
                ];
            }

            if ($syncStatus === 'Deleted') {
                continue;
            }

            $updates[] = [
                'range' => $this->googleSheets->a1Range($tabName, "S{$rowNumber}"),
                'values' => [['Deleted']],
            ];
            $markedDeleted++;
        }

        if ($rowCount + count($toAppend) > $maxRows) {
            throw new \RuntimeException('Increase GOOGLE_SHEETS_MAX_ROWS before appending more rows.');
        }
        if ((new SheetSyncChanges)->snapshot() !== $snapshot) {
            throw new \RuntimeException('Transactions changed during sync. Retrying at the next scheduled run.');
        }

        foreach (array_chunk($updates, 200) as $batch) {
            $this->googleSheets->updateRanges($batch);
        }
        foreach (array_chunk($toAppend, 200) as $batch) {
            $this->googleSheets->appendRows($tabName, $batch);
        }
        Cache::put($key, ['date' => $today, 'users' => $snapshot], now()->addDays(2));

        return [
            'scanned' => $scanned,
            'appended' => count($toAppend),
            'updated' => $updated,
            'skipped' => $skipped,
            'marked_deleted' => $markedDeleted,
        ];
    }

    private function forSheet(array $row): array
    {
        // USER_ENTERED otherwise removes leading zeros or converts numeric site IDs.
        if (is_numeric($row[self::SITE_ID_INDEX])) {
            $row[self::SITE_ID_INDEX] = "'".$row[self::SITE_ID_INDEX];
        }

        return $row;
    }

    private function validateHeaders(array $headers): void
    {
        if (($headers[self::SYNC_ID_INDEX] ?? null) !== 'App Transaction ID'
            || ($headers[self::SYNC_STATUS_INDEX] ?? null) !== 'Sync Status') {
            throw new \RuntimeException(
                'Header MainData-PC System tidak sepadan. Pastikan App Transaction ID berada di R1 dan Sync Status di S1.'
            );
        }
    }

    /**
     * @param array<int, array<int, mixed>> $values
     * @return array<string, array{row: int, values: array<int, mixed>}>
     */
    private function indexExistingRows(array $values): array
    {
        $indexed = [];

        foreach (array_slice($values, 1) as $offset => $row) {
            $transactionId = trim((string) ($row[self::SYNC_ID_INDEX] ?? ''));
            if ($transactionId === '') {
                continue;
            }

            if (isset($indexed[$transactionId])) {
                throw new \RuntimeException("App Transaction ID duplicate dalam row ".($offset + 2).': '.$transactionId);
            }

            $indexed[$transactionId] = [
                'row' => $offset + 2,
                'values' => $row,
            ];
        }

        return $indexed;
    }

    /**
     * @param array<int, mixed> $existing
     * @param array<int, mixed> $expected
     */
    private function sameRow(array $existing, array $expected): bool
    {
        for ($index = 0; $index < count($expected); $index++) {
            $existingValue = (string) ($existing[$index] ?? '');
            $expectedValue = (string) ($expected[$index] ?? '');

            if (in_array($index, self::DATE_COLUMN_INDICES, true)) {
                $existingValue = ltrim($existingValue, "'");
                $expectedValue = ltrim($expectedValue, "'");
            }

            if ($existingValue !== $expectedValue) {
                return false;
            }
        }

        return true;
    }
}
