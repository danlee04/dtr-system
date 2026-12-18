<?php

namespace Tests\Feature\Leave;

use App\Enums\LedgerKind;
use App\Models\LeaveCard;
use App\Models\LeaveCardLine;
use App\Models\LeaveLedgerEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveCardModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_card_without_a_post_date_is_a_draft(): void
    {
        $draft = LeaveCard::factory()->create(['posted_at' => null]);
        $posted = LeaveCard::factory()->create(['posted_at' => now()]);

        $this->assertTrue($draft->isDraft());
        $this->assertFalse($posted->isDraft());
        $this->assertTrue($draft->is(LeaveCard::draftFor($draft->employee)));
        $this->assertNull(LeaveCard::draftFor($posted->employee));
    }

    public function test_deleting_a_line_deletes_its_ledger_rows(): void
    {
        $line = LeaveCardLine::factory()->create();
        LeaveLedgerEntry::factory()->create([
            'employee_id' => $line->card->employee_id,
            'kind' => LedgerKind::LeaveCard,
            'leave_card_line_id' => $line->id,
        ]);

        $line->delete();

        $this->assertSame(0, LeaveLedgerEntry::query()->count());
    }

    public function test_only_staff_may_work_on_cards(): void
    {
        $draft = LeaveCard::factory()->create(['posted_at' => null]);
        $posted = LeaveCard::factory()->create(['posted_at' => now()]);

        foreach ([User::factory()->admin()->create(), User::factory()->create()] as $staff) {
            $this->assertTrue($staff->can('viewAny', LeaveCard::class));
            $this->assertTrue($staff->can('create', LeaveCard::class));
            $this->assertTrue($staff->can('update', $posted));
            $this->assertTrue($staff->can('delete', $posted));
            $this->assertTrue($staff->can('post', $draft));
            $this->assertFalse($staff->can('post', $posted));
        }

        $employee = User::factory()->employee()->create();

        foreach (['viewAny', 'create'] as $ability) {
            $this->assertFalse($employee->can($ability, LeaveCard::class));
        }

        foreach (['view', 'update', 'delete', 'post'] as $ability) {
            $this->assertFalse($employee->can($ability, $draft));
        }
    }
}
