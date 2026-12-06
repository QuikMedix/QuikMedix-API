<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The hub a scan was made at, so that a hub's refused scans can be listed on their own. */
    public function up(): void
    {
        if (Schema::hasTable('hub_scans') && ! Schema::hasColumn('hub_scans', 'hub_office_id')) {
            Schema::table('hub_scans', fn (Blueprint $table) => $table->unsignedBigInteger('hub_office_id')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('hub_scans') && Schema::hasColumn('hub_scans', 'hub_office_id')) {
            Schema::table('hub_scans', fn (Blueprint $table) => $table->dropColumn('hub_office_id'));
        }
    }
};
