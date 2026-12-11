<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array COLUMNS = ['slip_file', 'slip_name'];

    /**
     * The delivery slip a pharmacy uploaded to make an order is kept with the order, outside the
     * public folder, so that it can be given back with the receiver's signature on it.
     */
    public function up(): void
    {
        foreach (self::COLUMNS as $column) {
            if (Schema::hasTable('orders') && ! Schema::hasColumn('orders', $column)) {
                Schema::table('orders', fn (Blueprint $table) => $table->string($column, 190)->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $column) {
            if (Schema::hasTable('orders') && Schema::hasColumn('orders', $column)) {
                Schema::table('orders', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
