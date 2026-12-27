<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SheetSyncChanges
{
    public static function mark(Transaction $transaction): void
    {
        $ids = array_unique(array_filter([$transaction->user_id, $transaction->getRawOriginal('user_id')]));
        DB::afterCommit(static function () use ($ids) {
            try {
                foreach ($ids as $id) {
                    Cache::put("sheets:revision:$id", (string) Str::uuid(), now()->addDays(3));
                }
            } catch (\Throwable $error) {
                // A cache failure must not turn a committed expense into a failed request.
                report($error);
            }
        });
    }

    public function snapshot(): array
    {
        // Match Transaction::user(), including archived supervisors. The revision
        // also catches two edits with identical second-resolution timestamps.
        $users = User::withTrashed()->where('role', 'supervisor')->get(['id', 'name', 'department']);
        $keys = $users->map(fn ($user) => "sheets:revision:$user->id")->all();
        $revisions = $keys ? Cache::many($keys) : [];
        $counts = DB::table('transactions')->select('user_id')
            ->selectRaw('COUNT(*) as total, MAX(id) as latest_id, MAX(updated_at) as last_edit')
            ->groupBy('user_id')->get()->keyBy('user_id');

        return $users->mapWithKeys(fn ($user) => [$user->id => hash('sha256', serialize([
            $user->name, $user->department, $counts->get($user->id), $revisions["sheets:revision:$user->id"] ?? null,
        ]))])->all();
    }
}
