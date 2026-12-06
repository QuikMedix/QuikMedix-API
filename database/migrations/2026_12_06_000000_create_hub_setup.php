<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a hub is set up with: its shelves and storage places, its bins and where each bin
     * stands, and the operating settings a manager can change from Hub Settings.
     */
    public function up(): void
    {
        if (! Schema::hasTable('hub_shelves')) {
            Schema::create('hub_shelves', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('hub_office_id')->index();
                $table->string('name', 60);
                // regular: route bins stand here; fridge: refrigerated packages wait here; exception: packages with a problem are put here.
                $table->string('kind', 12)->default('regular');
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('hub_bins')) {
            Schema::create('hub_bins', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('hub_office_id');
                $table->string('code', 20);
                $table->unsignedBigInteger('shelf_id')->nullable();
                $table->boolean('active')->default(true);
                $table->timestamps();
                $table->unique(['hub_office_id', 'code']);
            });
        }
        if (! Schema::hasTable('hub_settings')) {
            Schema::create('hub_settings', function (Blueprint $table): void {
                $table->string('key', 40)->primary();
                $table->string('value', 100);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hub_settings');
        Schema::dropIfExists('hub_bins');
        Schema::dropIfExists('hub_shelves');
    }
};
