<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DataVersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_open_page_asks_for_the_version_and_it_changes_when_a_record_does(): void
    {
        $this->actingAs(User::factory()->create());

        // Every page carries the script that asks.
        $this->get(Dashboard::getUrl())->assertOk()->assertSee(str_replace('/', '\\/', route('data-version')), escape: false);

        $before = $this->getJson(route('data-version'))->assertOk()->json('version');
        $this->assertSame($before, $this->getJson(route('data-version'))->json('version'));

        $office = Office::factory()->create();
        $created = $this->getJson(route('data-version'))->json('version');
        $this->assertNotSame($before, $created);

        $office->delete();
        $this->assertNotSame($created, $this->getJson(route('data-version'))->json('version'));
    }

    public function test_only_someone_signed_in_may_ask(): void
    {
        $this->getJson(route('data-version'))->assertUnauthorized();
    }
}
