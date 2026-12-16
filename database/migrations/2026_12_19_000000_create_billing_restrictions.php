<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A Super Admin's lifting of a pharmacy's restriction for unpaid invoices: why, until when, by whom.
        // One that has not ended (ended_at empty) and has not run out (expires_at ahead) is in force.
        if (! Schema::hasTable('billing_overrides')) {
            Schema::create('billing_overrides', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('pharmacy_id');
                $table->string('reason', 500);
                $table->timestamp('expires_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('ended_at')->nullable();
                $table->unsignedBigInteger('ended_by')->nullable();
                $table->index('pharmacy_id');
            });
        }

        // What billing did about an invoice and when, each thing once for an invoice: the notice that it is
        // unpaid, the reminder, the restriction, the restoring; and what a Super Admin did (an override and its end).
        if (! Schema::hasTable('billing_events')) {
            Schema::create('billing_events', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('pharmacy_id');
                $table->unsignedBigInteger('billing_invoice_id')->nullable();
                $table->string('kind', 32);
                $table->string('note', 500)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index('pharmacy_id');
                $table->unique(['billing_invoice_id', 'kind']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_events');
        Schema::dropIfExists('billing_overrides');
    }
};
