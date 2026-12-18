<?php

namespace Database\Factories;

use App\Enums\CardLineKind;
use App\Models\LeaveCard;
use App\Models\LeaveCardLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeaveCardLine>
 */
class LeaveCardLineFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'leave_card_id' => LeaveCard::factory(),
            'posted_on' => '2026-03-31',
            'kind' => CardLineKind::Other,
            'particulars' => 'Correction',
        ];
    }
}
