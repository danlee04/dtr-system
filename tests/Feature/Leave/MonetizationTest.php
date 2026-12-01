<?php

namespace Tests\Feature\Leave;

use App\Models\Employee;
use App\Services\Leave\Monetization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MonetizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // SG 11 Step 2 is 31,820 on the 2026 schedule the migration loads.
        $this->travelTo('2026-12-01');
    }

    public function test_regular_and_special_follow_hrs_formula(): void
    {
        // S × D × 0.0481927 (HR, 2026-12-01). Regular: VL less the 5 kept, at most 30. Special: half of VL and SL.
        // Terminal leave: all of VL and SL, on retiring or leaving.
        $employee = Employee::factory()->create(['salary_grade' => 11, 'salary_step' => 2]);

        $result = Monetization::for($employee, ['VL' => '20.000', 'SL' => '40.000']);

        $this->assertSame('31820.00', $result['salary']);
        $this->assertSame([
            ['regular', true, '15.000', '23002.38'],
            ['special', true, '30.000', '46004.75'],
            ['terminal', true, '60.000', '92009.50'],
        ], array_map(fn (array $row): array => [$row['kind'], $row['eligible'], $row['days'], $row['amount']], $result['rows']));
    }

    public function test_regular_needs_fifteen_days_of_vl_and_stops_at_thirty(): void
    {
        $employee = Employee::factory()->create(['salary_grade' => 11, 'salary_step' => 2]);

        $short = Monetization::for($employee, ['VL' => '14.999', 'SL' => '10.000'])['rows'][0];
        $long = Monetization::for($employee, ['VL' => '80.000', 'SL' => '0.000'])['rows'][0];

        $this->assertSame([false, null, null], [$short['eligible'], $short['days'], $short['amount']]);
        $this->assertSame('30.000', $long['days']);
    }

    public function test_no_amount_without_a_salary_grade(): void
    {
        $result = Monetization::for(Employee::factory()->create(), ['VL' => '20.000', 'SL' => '20.000']);

        $this->assertNull($result['salary']);
        $this->assertSame(['15.000', null], [$result['rows'][0]['days'], $result['rows'][0]['amount']]);
    }
}
