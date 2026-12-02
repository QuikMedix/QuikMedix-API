<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A route's estimated duration, its closing at the hub, what a hub check-in expected and
     * received by package, and the driver's arrivals at stops.
     */
    public function up(): void
    {
        $add = function (string $table, array $columns): void {
            foreach ($columns as $name => $define) {
                if (Schema::hasTable($table) && ! Schema::hasColumn($table, $name)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $define($blueprint));
                }
            }
        };
        $add('route_offers', [
            'minutes' => fn (Blueprint $table) => $table->unsignedInteger('minutes')->nullable(),
            'closed_at' => fn (Blueprint $table) => $table->timestamp('closed_at')->nullable(),
            'closed_by' => fn (Blueprint $table) => $table->unsignedBigInteger('closed_by')->nullable(),
        ]);
        $add('driver_settlements', [
            'route_offer_id' => fn (Blueprint $table) => $table->unsignedBigInteger('route_offer_id')->nullable()->index(),
            // JSON lists of package (order) numbers: expected back, received, and scanned though not expected.
            'expected' => fn (Blueprint $table) => $table->text('expected')->nullable(),
            'received' => fn (Blueprint $table) => $table->text('received')->nullable(),
            'unexpected' => fn (Blueprint $table) => $table->text('unexpected')->nullable(),
            // What did not match when staff last tried to close, as sentences.
            'discrepancies' => fn (Blueprint $table) => $table->text('discrepancies')->nullable(),
            'zero_confirmed' => fn (Blueprint $table) => $table->boolean('zero_confirmed')->default(false),
            'closed_by' => fn (Blueprint $table) => $table->unsignedBigInteger('closed_by')->nullable(),
            'closed_at' => fn (Blueprint $table) => $table->timestamp('closed_at')->nullable(),
        ]);
        if (! Schema::hasTable('stop_arrivals')) {
            Schema::create('stop_arrivals', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('driver_id')->index();
                // pharmacy, patient or office, and its id, as on the driver's route.
                $table->string('type', 10);
                $table->unsignedBigInteger('type_id');
                $table->string('location', 50)->nullable();
                $table->unsignedInteger('distance_feet')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stop_arrivals');
        if (Schema::hasIndex('driver_settlements', ['route_offer_id'])) {
            Schema::table('driver_settlements', fn (Blueprint $table) => $table->dropIndex(['route_offer_id']));
        }
        foreach (['route_offers' => ['minutes', 'closed_at', 'closed_by'], 'driver_settlements' => ['route_offer_id', 'expected', 'received', 'unexpected', 'discrepancies', 'zero_confirmed', 'closed_by', 'closed_at']] as $name => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasColumn($name, $column)) {
                    Schema::table($name, fn (Blueprint $table) => $table->dropColumn($column));
                }
            }
        }
    }
};
