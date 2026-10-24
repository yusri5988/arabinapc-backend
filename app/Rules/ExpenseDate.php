<?php

namespace App\Rules;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ExpenseDate implements ValidationRule
{
    private CarbonImmutable $createdAt;

    public function __construct(?CarbonInterface $createdAt = null)
    {
        $this->createdAt = CarbonImmutable::instance($createdAt ?? now());
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $date = CarbonImmutable::parse($value, $this->createdAt->timezone)->startOfDay();

        if ($date->format('Y-m') === $this->createdAt->format('Y-m')) {
            return;
        }

        $previousMonth = $this->createdAt->startOfMonth()->subMonth();
        $weekStart = $this->createdAt->startOfWeek(CarbonInterface::MONDAY);
        $weekEnd = $this->createdAt->endOfWeek(CarbonInterface::SUNDAY);

        if ($date->format('Y-m') === $previousMonth->format('Y-m')
            && $date->betweenIncluded($weekStart, $weekEnd)) {
            return;
        }

        $fail('Tarikh expense mesti dalam bulan dan tahun yang sama dengan Date Created. Bulan sebelumnya hanya dibenarkan jika dalam minggu yang sama (Isnin hingga Ahad).');
    }
}
