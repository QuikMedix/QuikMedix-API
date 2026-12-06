<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The bins a route was given after its first one, when the first was full. The first bin
     * stays on the route itself (route_offers.bin).
     */
    public function up(): void
    {
        if (! Schema::hasTable('route_offer_bins')) {
            Schema::create('route_offer_bins', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('route_offer_id')->index();
                $table->unsignedBigInteger('hub_office_id');
                $table->string('bin', 20);
                $table->unsignedBigInteger('added_by')->nullable();
                // Scanned back in at check-out, by whom; or the route was closed without it.
                $table->timestamp('returned_at')->nullable();
                $table->unsignedBigInteger('returned_by')->nullable();
                $table->timestamp('missing_at')->nullable();
                $table->timestamps();
                $table->unique(['route_offer_id', 'bin']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('route_offer_bins');
    }
};
