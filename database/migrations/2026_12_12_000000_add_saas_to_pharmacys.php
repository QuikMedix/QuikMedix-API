<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A pharmacy that subscribes to the QuikMedix software to run deliveries with its own
     * drivers. Only such a pharmacy's staff see Drivers, Process and Routes in their portal.
     * Off for every pharmacy until a manager turns it on.
     */
    public function up(): void
    {
        if (Schema::hasTable('pharmacys') && ! Schema::hasColumn('pharmacys', 'saas')) {
            Schema::table('pharmacys', fn (Blueprint $table) => $table->boolean('saas')->default(false));
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('pharmacys') && Schema::hasColumn('pharmacys', 'saas')) {
            Schema::table('pharmacys', fn (Blueprint $table) => $table->dropColumn('saas'));
        }
    }
};
