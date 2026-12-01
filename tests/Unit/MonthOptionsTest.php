<?php

namespace Tests\Unit;

use App\Services\MonthOptions;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class MonthOptionsTest extends TestCase
{
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_every_month_of_the_year_and_the_extra_ones_newest_first(): void
    {
        // A dropdown of complete months (HR, 2026-12-01), with an earlier month that has data and next year's January.
        CarbonImmutable::setTestNow('2026-12-01');

        $options = MonthOptions::options(['2025-12', '2027-01', '2026-03', 'not a month']);

        $this->assertSame(['2027-01', '2026-12', '2026-11'], array_slice(array_keys($options), 0, 3));
        $this->assertSame(['2026-01' => 'January 2026', '2025-12' => 'December 2025'], array_slice($options, -2, 2, true));
        $this->assertCount(14, $options);
    }
}
