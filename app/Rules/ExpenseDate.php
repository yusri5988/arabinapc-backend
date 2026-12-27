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

        if ($date->year === $this->createdAt->year) {
            return;
        }

        $fail('Tarikh expense mesti dalam tahun yang sama dengan Date Created.');
    }
}
