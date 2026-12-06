<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The route bin coming back to the hub at check-out, and a record of every scan at the hub
     * with who made it, so that a refused scan is not lost.
     */
    public function up(): void
    {
        foreach ([
            // The bin went out with the driver and was scanned back in, by whom; or the route was closed without it.
            'bin_returned_at' => fn (Blueprint $table) => $table->timestamp('bin_returned_at')->nullable(),
            'bin_returned_by' => fn (Blueprint $table) => $table->unsignedBigInteger('bin_returned_by')->nullable(),
            'bin_missing_at' => fn (Blueprint $table) => $table->timestamp('bin_missing_at')->nullable(),
        ] as $name => $define) {
            if (Schema::hasTable('route_offers') && ! Schema::hasColumn('route_offers', $name)) {
                Schema::table('route_offers', fn (Blueprint $table) => $define($table));
            }
        }
        if (! Schema::hasTable('hub_scans')) {
            Schema::create('hub_scans', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('staff_id')->nullable();
                // receive, sort, checkout or bin_return.
                $table->string('action', 12);
                $table->string('code', 40);
                $table->unsignedBigInteger('order_id')->nullable()->index();
                // ok, duplicate or refused.
                $table->string('result', 12);
                $table->string('message', 255)->nullable();
                $table->timestamp('created_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hub_scans');
        foreach (['bin_returned_at', 'bin_returned_by', 'bin_missing_at'] as $name) {
            if (Schema::hasTable('route_offers') && Schema::hasColumn('route_offers', $name)) {
                Schema::table('route_offers', fn (Blueprint $table) => $table->dropColumn($name));
            }
        }
    }
};
