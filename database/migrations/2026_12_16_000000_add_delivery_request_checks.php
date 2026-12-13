<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A request to leave medication unattended is checked before the pharmacy is asked:
     *
     * - not_home_codes: the code texted to the customer's phone to confirm who is asking. Only a
     *   keyed hash of the code is kept, with the last four digits of the number it went to.
     * - not_home_requests.photo: the picture the app's camera took while the customer signed,
     *   kept outside the public folder. verified_at and verified_phone: when the code was
     *   confirmed, and the last four digits of the number.
     */
    public function up(): void
    {
        if (! Schema::hasTable('not_home_codes')) {
            Schema::create('not_home_codes', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('order_id');
                $table->unsignedBigInteger('patient_id');
                $table->string('code_hash', 64);
                $table->string('phone', 8);
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('verified_at')->nullable();
                $table->timestamp('used_at')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['order_id', 'patient_id']);
            });
        }
        if (Schema::hasTable('not_home_requests') && ! Schema::hasColumn('not_home_requests', 'photo')) {
            Schema::table('not_home_requests', function (Blueprint $table): void {
                $table->string('photo', 120)->nullable();
                $table->timestamp('verified_at')->nullable();
                $table->string('verified_phone', 8)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('not_home_codes');
        if (Schema::hasTable('not_home_requests') && Schema::hasColumn('not_home_requests', 'photo')) {
            Schema::table('not_home_requests', fn (Blueprint $table) => $table->dropColumn(['photo', 'verified_at', 'verified_phone']));
        }
    }
};
