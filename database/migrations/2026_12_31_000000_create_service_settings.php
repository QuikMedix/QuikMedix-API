<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the Super Admin switched on the Service Areas page: whether orders are checked against the map.
        if (! Schema::hasTable('service_settings')) {
            Schema::create('service_settings', function (Blueprint $table): void {
                $table->string('key', 40)->primary();
                $table->string('value', 100)->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('service_settings');
    }
};
