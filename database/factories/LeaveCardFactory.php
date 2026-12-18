<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\LeaveCard;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeaveCard>
 */
class LeaveCardFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'year' => 2026,
            'posted_at' => null,
        ];
    }

    public function posted(): static
    {
        return $this->state(fn (): array => ['posted_at' => now()]);
    }
}
