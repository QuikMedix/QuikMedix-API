<?php

namespace Tests\Feature\Migrations;

use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The route closing migration can be taken back and run again.
 */
class RouteClosingRollbackTest extends TestCase
{
    public function test_it_rolls_back_and_runs_again(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertTrue(Schema::hasColumn('driver_settlements', 'route_offer_id'));

        $this->artisan('migrate:rollback', ['--force' => true, '--path' => 'database/migrations/2026_12_02_000000_add_route_closing.php'])->assertSuccessful();
        $this->assertFalse(Schema::hasColumn('driver_settlements', 'route_offer_id'));
        $this->assertFalse(Schema::hasColumn('route_offers', 'closed_at'));
        $this->assertFalse(Schema::hasTable('stop_arrivals'));

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertTrue(Schema::hasColumn('driver_settlements', 'route_offer_id'));
        $this->assertTrue(Schema::hasTable('stop_arrivals'));
    }
}
