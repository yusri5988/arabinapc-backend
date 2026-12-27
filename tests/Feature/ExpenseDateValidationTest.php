<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ExpenseDateValidationTest extends TestCase
{
    use RefreshDatabase;

    public static function expenseDates(): iterable
    {
        $cases = [
            'same month, earlier week' => ['2026-10-21', '2026-10-01', true],
            'same month, later date' => ['2026-10-21', '2026-10-31', true],
            'previous month, same week Monday' => ['2026-10-01', '2026-09-28', true],
            'previous month, same week Sunday submission' => ['2026-10-04', '2026-09-30', true],
            'previous month, previous Sunday' => ['2026-10-01', '2026-09-27', true],
            'previous month after Monday rollover' => ['2026-10-05', '2026-09-30', true],
            'two months before creation' => ['2026-10-01', '2026-08-31', true],
            'first day of creation year' => ['2026-11-02', '2026-01-01', true],
            'last day of creation year' => ['2026-11-02', '2026-12-31', true],
            'previous year, same week' => ['2027-01-01', '2026-12-28', false],
            'previous year, previous week' => ['2027-01-01', '2026-12-27', false],
            'same month number, previous year' => ['2026-10-01', '2025-10-01', false],
            'leap day, same week' => ['2024-03-01', '2024-02-29', true],
            'leap day, earlier month' => ['2024-11-02', '2024-02-29', true],
            'next month within same week' => ['2026-09-30', '2026-10-01', true],
            'next year, same week' => ['2026-12-31', '2027-01-01', false],
            'invalid date' => ['2026-10-01', '2026-02-30', false],
            'invalid leap day' => ['2026-11-02', '2026-02-29', false],
        ];

        foreach (['staff', 'admin'] as $role) {
            foreach ($cases as $name => [$createdAt, $date, $allowed]) {
                yield "$role: $name" => [$role, $createdAt, $date, $allowed];
            }
        }
    }

    #[DataProvider('expenseDates')]
    public function test_expense_date_is_validated_before_saving(string $role, string $createdAt, string $date, bool $allowed): void
    {
        $this->travelTo(Carbon::parse($createdAt.' 12:00:00'));
        $supervisor = User::factory()->supervisor()->create();
        $user = $role === 'admin' ? User::factory()->admin()->create() : $supervisor;
        $endpoint = $role === 'admin' ? '/api/admin/transactions' : '/api/supervisor/expense';

        $response = $this->actingAs($user)->postJson($endpoint, [
            ...$this->expensePayload($date),
            'supervisor_id' => $supervisor->id,
            'type' => 'expense',
        ]);

        if ($allowed) {
            $response->assertStatus($role === 'admin' ? 201 : 200);
            $this->assertDatabaseHas('transactions', ['user_id' => $supervisor->id, 'type' => 'expense']);
            $this->assertEquals(-10, (float) $supervisor->fresh()->balance);
        } else {
            $response->assertUnprocessable()->assertJsonValidationErrors('date');
            if (substr($createdAt, 0, 4) !== substr($date, 0, 4)) {
                $response->assertJsonPath('errors.date.0', 'Tarikh expense mesti dalam tahun yang sama dengan Date Created.');
            }
            $this->assertDatabaseCount('transactions', 0);
            $this->assertEquals(0, (float) $supervisor->fresh()->balance);
        }
    }

    public function test_edit_uses_original_created_at_even_when_edited_months_later(): void
    {
        $this->travelTo(Carbon::parse('2026-10-01 12:00:00'));
        $admin = User::factory()->admin()->create();
        $supervisor = User::factory()->supervisor()->create();
        $expense = Transaction::create([
            ...$this->expensePayload('2026-10-01'),
            'user_id' => $supervisor->id,
            'type' => 'expense',
        ]);
        $createdAt = $expense->created_at->toDateTimeString();
        $this->travelTo(Carbon::parse('2027-01-15 12:00:00'));

        $this->actingAs($admin)
            ->putJson("/api/admin/transactions/{$expense->id}", $this->expensePayload('2026-01-01'))
            ->assertOk();

        $this->assertSame('2026-01-01', $expense->fresh()->date->toDateString());
        $this->assertSame($createdAt, $expense->fresh()->created_at->toDateTimeString());

        $this->actingAs($admin)
            ->putJson("/api/admin/transactions/{$expense->id}", $this->expensePayload('2026-12-31'))
            ->assertOk();

        foreach (['2025-12-31', '2027-01-15'] as $date) {
            $this->actingAs($admin)
                ->putJson("/api/admin/transactions/{$expense->id}", $this->expensePayload($date))
                ->assertUnprocessable()
                ->assertJsonValidationErrors('date');
        }

        $this->assertSame('2026-12-31', $expense->fresh()->date->toDateString());
        $this->assertSame($createdAt, $expense->fresh()->created_at->toDateTimeString());
    }

    public function test_topup_dates_are_not_restricted_by_expense_rule(): void
    {
        $this->travelTo(Carbon::parse('2026-10-01 12:00:00'));
        $admin = User::factory()->admin()->create();
        $supervisor = User::factory()->supervisor()->create();

        $response = $this->actingAs($admin)->postJson('/api/admin/transactions', [
            'supervisor_id' => $supervisor->id,
            'type' => 'topup',
            'amount' => 100,
            'date' => '2024-01-01',
        ])->assertCreated();

        $this->putJson('/api/admin/transactions/'.$response->json('transaction.id'), [
            'amount' => 150,
            'date' => '2024-02-01',
        ])->assertOk();
    }

    private function expensePayload(string $date): array
    {
        return [
            'amount' => 10,
            'details' => 'Site Meal',
            'description' => 'Lunch',
            'site_id' => 'A101',
            'receipt_url' => '/storage/receipts/A101/receipt.jpg',
            'date' => $date,
        ];
    }
}
