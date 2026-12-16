<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What a Super Admin set for billing on the billing page: which parts run by themselves, and the
        // times of the weekly schedule. A setting that is not here has its default (config/billing.php).
        if (! Schema::hasTable('billing_settings')) {
            Schema::create('billing_settings', function (Blueprint $table): void {
                $table->id();
                $table->string('key', 64);
                $table->string('value', 191)->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->unique('key');
            });
        }

        // A payment that did not go through Square (a check, a bank transfer, cash), written down by a Super
        // Admin: how it was paid and what identifies it.
        Schema::table('billing_payments', function (Blueprint $table): void {
            if (! Schema::hasColumn('billing_payments', 'method')) {
                $table->string('method', 32)->nullable();
                $table->string('reference', 191)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('billing_payments', function (Blueprint $table): void {
            if (Schema::hasColumn('billing_payments', 'method')) {
                $table->dropColumn(['method', 'reference']);
            }
        });
        Schema::dropIfExists('billing_settings');
    }
};
