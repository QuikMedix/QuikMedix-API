<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A driver's day at the hub: checking in, the driver's license verified, the route's bin
     * scanned, the packages loaded, the route started, the return, and the check-out by hub
     * staff. One row per check-in; the attendance record.
     *
     * Nothing of the license is kept but when it was verified, when it expires and how the
     * check came out.
     */
    public function up(): void
    {
        if (Schema::hasTable('driver_sessions')) {
            return;
        }
        Schema::create('driver_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('driver_id')->index();
            $table->unsignedBigInteger('hub_office_id')->nullable();
            $table->unsignedBigInteger('route_offer_id')->nullable();
            $table->timestamp('checked_in_at')->nullable()->index();
            $table->string('check_in_location', 50)->nullable();
            $table->unsignedInteger('check_in_distance_feet')->nullable();
            // Hub staff who checked the driver in by hand, with the reason; empty when the driver did.
            $table->unsignedBigInteger('check_in_by')->nullable();
            $table->string('check_in_note', 400)->nullable();
            // verified, name_mismatch, expired or unreadable.
            $table->string('license_result', 20)->nullable();
            $table->timestamp('license_checked_at')->nullable();
            $table->timestamp('license_verified_at')->nullable();
            $table->date('license_expires_on')->nullable();
            $table->unsignedBigInteger('license_accepted_by')->nullable();
            $table->string('license_note', 400)->nullable();
            $table->string('bin', 20)->nullable();
            $table->timestamp('bin_scanned_at')->nullable();
            // A manager let the route leave with a package not scanned, with the reason.
            $table->unsignedBigInteger('load_accepted_by')->nullable();
            $table->string('load_note', 400)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->timestamp('checked_out_at')->nullable();
            $table->unsignedBigInteger('checked_out_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_sessions');
    }
};
