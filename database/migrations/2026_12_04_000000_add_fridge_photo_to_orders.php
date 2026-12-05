<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The driver's photo of a fridge order's medication inside the portable fridge, for the
     * pharmacy to see: where the picture is, when it was taken and by which driver.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('orders', 'fridge_photo')) {
                $table->string('fridge_photo', 191)->nullable();
            }
            if (! Schema::hasColumn('orders', 'fridge_photo_at')) {
                $table->timestamp('fridge_photo_at')->nullable();
            }
            if (! Schema::hasColumn('orders', 'fridge_photo_by')) {
                $table->unsignedBigInteger('fridge_photo_by')->nullable();
            }
        });
    }

    public function down(): void
    {
        foreach (['fridge_photo', 'fridge_photo_at', 'fridge_photo_by'] as $column) {
            if (Schema::hasColumn('orders', $column)) {
                Schema::table('orders', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
