<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * "I won't be home" in the patient app: a patient asks for the package to be left at a spot
     * they name and sign for, or for the delivery to move to another day.
     *
     * - orders.unattended: whether the pharmacy lets this order be left unattended. Empty means
     *   the delivery option decides ("Leave at door", "Leave with front desk").
     * - not_home_requests: each request with what it asked and what became of it.
     * - order_events: everything that happens to an order because of such a request, with who did
     *   it and when. The pharmacy, dispatch and the super admin read the same rows.
     */
    public function up(): void
    {
        if (Schema::hasTable('orders') && ! Schema::hasColumn('orders', 'unattended')) {
            Schema::table('orders', fn (Blueprint $table) => $table->boolean('unattended')->nullable());
        }
        if (! Schema::hasTable('not_home_requests')) {
            Schema::create('not_home_requests', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('order_id')->index();
                $table->unsignedBigInteger('patient_id');
                $table->string('kind', 20);
                $table->string('status', 30)->index();
                $table->string('spot', 300)->nullable();
                $table->string('signature', 190)->nullable();
                $table->decimal('copay_amount', 10, 2)->default(0);
                $table->string('copay_state', 20)->default('none');
                $table->unsignedBigInteger('decided_by')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->string('decision_note', 500)->nullable();
                $table->date('old_date')->nullable();
                $table->date('new_date')->nullable();
                $table->unsignedBigInteger('driver_id')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('order_events')) {
            Schema::create('order_events', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('order_id')->index();
                $table->string('kind', 40);
                $table->string('text', 700);
                $table->unsignedBigInteger('actor_id')->nullable();
                $table->string('actor_name', 120)->nullable();
                $table->string('actor_role', 30)->nullable();
                $table->string('file', 190)->nullable();
                $table->timestamp('created_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_events');
        Schema::dropIfExists('not_home_requests');
        if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'unattended')) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('unattended'));
        }
    }
};
