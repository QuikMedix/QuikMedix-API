<?php

use App\Support\ServiceMap;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row for each state and the District of Columbia: which of the two delivery networks is
        // open there, each by itself, the hub its Next Day packages go through, and what has to be in
        // place before a market is opened.
        if (! Schema::hasTable('service_states')) {
            Schema::create('service_states', function (Blueprint $table): void {
                $table->string('code', 2)->primary();
                $table->string('name', 40);
                $table->boolean('same_day')->default(false);
                $table->boolean('next_day')->default(false);
                $table->unsignedBigInteger('next_day_hub_id')->nullable();
                $table->boolean('pharmacy_registration')->default(false);
                $table->boolean('driver_registration')->default(false);
                $table->boolean('compliance_approved')->default(false);
                $table->boolean('operational_ready')->default(false);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });

            // The market QuikMedix works in today starts open for Same Day and approved; every other state
            // starts closed. Next Day opens in a state once it is given a hub (the first one: ServiceMap::launch).
            foreach (ServiceMap::STATES as $code => $name) {
                $on = in_array($code, ServiceMap::LAUNCH_STATES, true);
                DB::table('service_states')->insert(['code' => $code, 'name' => $name, 'same_day' => $on, 'next_day' => false, 'pharmacy_registration' => $on, 'driver_registration' => $on,
                    'compliance_approved' => $on, 'operational_ready' => $on, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        // Which offices work as hubs, and whether each is in use. An office with no row here is an active hub, as before.
        if (! Schema::hasTable('service_hubs')) {
            Schema::create('service_hubs', function (Blueprint $table): void {
                $table->unsignedBigInteger('office_id')->primary();
                $table->boolean('active')->default(true);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('service_hubs');
        Schema::dropIfExists('service_states');
    }
};
