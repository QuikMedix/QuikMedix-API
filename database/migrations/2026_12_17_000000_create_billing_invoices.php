<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A pharmacy's invoice for one Monday-to-Sunday billing week, as it was made. Its amounts are
        // never worked out again: a later correction is recorded apart. One for a pharmacy and a week.
        if (! Schema::hasTable('billing_invoices')) {
            Schema::create('billing_invoices', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('pharmacy_id');
                $table->date('week_from');
                $table->date('week_to');
                $table->unsignedInteger('line_count')->default(0);
                $table->decimal('charges', 10, 2);
                $table->decimal('copay_credit', 10, 2)->default(0);
                $table->decimal('total', 10, 2);
                $table->string('status', 16)->default('open');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->unique(['pharmacy_id', 'week_from']);
            });
        }

        // What is on each invoice: an attempt at the door, an order billed whole (from before attempts
        // were written down), or a co-pay collected for the pharmacy (a credit, below zero).
        // billed_key says what the line bills ("attempt:12", "order:7", "copay:7") and is unique:
        // nothing can be put on two invoices, whatever runs twice.
        if (! Schema::hasTable('billing_invoice_lines')) {
            Schema::create('billing_invoice_lines', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('billing_invoice_id');
                $table->unsignedBigInteger('pharmacy_id');
                $table->unsignedBigInteger('order_id');
                $table->unsignedBigInteger('attempt_id')->nullable();
                $table->string('kind', 16);
                $table->unsignedSmallInteger('number')->nullable();
                $table->string('outcome', 16)->nullable();
                $table->string('service', 50)->nullable();
                $table->dateTime('happened_at');
                $table->decimal('amount', 10, 2);
                $table->string('billed_key', 40);
                $table->index('billing_invoice_id');
                $table->index('order_id');
                $table->unique('billed_key');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_invoice_lines');
        Schema::dropIfExists('billing_invoices');
    }
};
