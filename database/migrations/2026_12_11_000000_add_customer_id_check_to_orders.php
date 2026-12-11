<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array COLUMNS = ['id_check', 'id_check_at', 'id_check_by', 'id_check_name', 'id_check_expires', 'id_photo', 'id_photo_at'];

    /**
     * An order the pharmacy wants handed over only against the customer's ID: the driver scans
     * the ID and photographs its front. What is kept of the scan is the name on the ID, when it
     * expires, when it was scanned and by whom; the photo is kept outside the public folder.
     */
    public function up(): void
    {
        foreach (self::COLUMNS as $column) {
            if (Schema::hasTable('orders') && ! Schema::hasColumn('orders', $column)) {
                Schema::table('orders', function (Blueprint $table) use ($column): void {
                    match ($column) {
                        'id_check' => $table->boolean($column)->default(false),
                        'id_check_at', 'id_photo_at' => $table->timestamp($column)->nullable(),
                        'id_check_by' => $table->unsignedBigInteger($column)->nullable(),
                        'id_check_name' => $table->string($column, 120)->nullable(),
                        'id_check_expires' => $table->date($column)->nullable(),
                        'id_photo' => $table->string($column, 190)->nullable(),
                    };
                });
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
