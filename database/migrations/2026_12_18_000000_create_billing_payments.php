<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How a weekly invoice was paid: what came from the prepaid balance, what was charged to the card, and when.
        Schema::table('billing_invoices', function (Blueprint $table): void {
            if (! Schema::hasColumn('billing_invoices', 'balance_applied')) {
                $table->decimal('balance_applied', 10, 2)->default(0);
                $table->decimal('charged', 10, 2)->default(0);
                $table->timestamp('paid_at')->nullable();
            }
        });

        // Every attempt to pay a weekly invoice, whatever came of it. status: started (the balance is set aside
        // and Square was asked, its answer not known yet), pending (Square has the payment and has not finished
        // it), completed, failed. The key is the one Square was given: asking again with it never charges twice.
        if (! Schema::hasTable('billing_payments')) {
            Schema::create('billing_payments', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('billing_invoice_id');
                $table->unsignedBigInteger('pharmacy_id');
                $table->string('kind', 16);
                $table->decimal('amount', 10, 2);
                $table->decimal('balance_applied', 10, 2)->default(0);
                $table->string('idempotency_key', 45)->nullable();
                $table->string('square_payment_id', 191)->nullable();
                $table->string('status', 16);
                $table->text('error')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->index('billing_invoice_id');
                $table->index('status');
                $table->unique('idempotency_key');
            });
        }

        // A pharmacy's own billing choices. AutoPay is off until the pharmacy turns it on, and says who did and when.
        if (! Schema::hasTable('billing_accounts')) {
            Schema::create('billing_accounts', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('pharmacy_id');
                $table->boolean('autopay')->default(false);
                $table->timestamp('autopay_since')->nullable();
                $table->unsignedBigInteger('autopay_by')->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->unique('pharmacy_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_accounts');
        Schema::dropIfExists('billing_payments');
        Schema::table('billing_invoices', function (Blueprint $table): void {
            if (Schema::hasColumn('billing_invoices', 'balance_applied')) {
                $table->dropColumn(['balance_applied', 'charged', 'paid_at']);
            }
        });
    }
};
