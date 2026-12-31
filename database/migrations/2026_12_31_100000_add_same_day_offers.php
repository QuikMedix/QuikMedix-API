<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Same Day offers the system makes itself: an offer straight from one pharmacy to its
     * patients, with no hub, shown to the drivers near that pharmacy.
     */
    public function up(): void
    {
        if (Schema::hasTable('route_offers') && ! Schema::hasColumn('route_offers', 'same_day')) {
            Schema::table('route_offers', function (Blueprint $table): void {
                $table->boolean('same_day')->default(false);
                // The pharmacy the offer starts at, and where that is as "lat,lng": drivers are matched by their distance from it.
                $table->unsignedBigInteger('pharmacy_id')->nullable()->index();
                $table->string('origin', 50)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('route_offers') && Schema::hasColumn('route_offers', 'same_day')) {
            Schema::table('route_offers', function (Blueprint $table): void {
                $table->dropIndex(['pharmacy_id']);
                $table->dropColumn(['same_day', 'pharmacy_id', 'origin']);
            });
        }
    }
};
