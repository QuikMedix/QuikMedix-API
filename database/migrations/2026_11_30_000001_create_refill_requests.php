<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Refills a patient asks their pharmacy for in the app, and the pharmacy's answer.
     */
    public function up(): void
    {
        if (Schema::hasTable('refill_requests')) {
            return;
        }
        Schema::create('refill_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('pharmacy_id');
            // The earlier order to fill again, when the patient picked one.
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('note', 500)->nullable();
            // pending, approved or declined.
            $table->string('status', 10)->default('pending');
            $table->string('answer', 500)->nullable();
            $table->unsignedBigInteger('answered_by')->nullable();
            $table->timestamp('answered_at')->nullable();
            // The order the pharmacy made from an approved request.
            $table->unsignedBigInteger('new_order_id')->nullable();
            $table->timestamps();
            $table->index(['pharmacy_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refill_requests');
    }
};
