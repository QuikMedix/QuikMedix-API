<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A route offer gets a name dispatch can type, such as "Brooklyn" or "Bergen County morning".
     * Offers made before this are shown under the name of their zone.
     */
    public function up(): void
    {
        if (Schema::hasTable('route_offers') && ! Schema::hasColumn('route_offers', 'name')) {
            Schema::table('route_offers', function (Blueprint $table): void {
                $table->string('name', 100)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('route_offers', 'name')) {
            Schema::table('route_offers', function (Blueprint $table): void {
                $table->dropColumn('name');
            });
        }
    }
};
