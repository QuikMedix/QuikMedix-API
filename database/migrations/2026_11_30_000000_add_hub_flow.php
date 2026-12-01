<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The hub in a route: which hub a route works from and the bin its packages are sorted into,
     * where each order of a route goes (to the patient, to the hub, or from the hub to the
     * patient), when a patient was told their delivery is out, and what a driver handed in at
     * the end of a route.
     */
    public function up(): void
    {
        if (Schema::hasTable('route_offers') && ! Schema::hasColumn('route_offers', 'hub_office_id')) {
            Schema::table('route_offers', function (Blueprint $table): void {
                $table->unsignedBigInteger('hub_office_id')->nullable();
                $table->string('bin', 10)->nullable();
            });
        }
        if (Schema::hasTable('route_offer_orders') && ! Schema::hasColumn('route_offer_orders', 'leg')) {
            Schema::table('route_offer_orders', function (Blueprint $table): void {
                // deliver: pharmacy to patient; to_hub: pharmacy to hub; from_hub: hub to patient.
                $table->string('leg', 10)->default('deliver');
                $table->unsignedSmallInteger('sorted_bags')->default(0);
            });
        }
        if (Schema::hasTable('orders') && ! Schema::hasColumn('orders', 'start_notice_at')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->timestamp('start_notice_at')->nullable();
            });
        }
        if (! Schema::hasTable('driver_settlements')) {
            Schema::create('driver_settlements', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('driver_id')->index();
                $table->unsignedBigInteger('office_id')->nullable();
                $table->decimal('cash_expected', 10, 2)->default(0);
                $table->decimal('check_expected', 10, 2)->default(0);
                $table->decimal('cash_received', 10, 2)->default(0);
                $table->decimal('check_received', 10, 2)->default(0);
                $table->unsignedSmallInteger('packages_missing')->default(0);
                $table->string('note', 500)->nullable();
                // settled: everything was accounted for; review: a manager has to look at a shortage or a missing package.
                $table->string('status', 10)->default('settled')->index();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_settlements');
        foreach (['orders' => ['start_notice_at'], 'route_offer_orders' => ['leg', 'sorted_bags'], 'route_offers' => ['hub_office_id', 'bin']] as $name => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasColumn($name, $column)) {
                    Schema::table($name, fn (Blueprint $table) => $table->dropColumn($column));
                }
            }
        }
    }
};
