<?php

namespace Database\Factories;

use App\Models\SalarySchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SalarySchedule>
 */
class SalaryScheduleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'year' => 2027,
            'grade' => fake()->numberBetween(1, SalarySchedule::GRADES),
            'step' => fake()->numberBetween(1, SalarySchedule::STEPS),
            'monthly_salary' => fake()->numberBetween(15000, 400000),
        ];
    }
}
