<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a saved price table is given for the cells it does not have yet, in USD: Manhattan's
     * own row, and what a 2nd and a 3rd attempt cost for each destination. Written out here so
     * that this migration always does the same thing, whatever the application's standard
     * prices become later.
     */
    private const array ADDED = [
        'manh' => [1 => 8.50, 2 => 12.00, 3 => 25.00, 'a2' => 6.00, 'a3' => 6.00],
        'nyc' => ['a2' => 6.00, 'a3' => 6.00],
        'near' => ['a2' => 7.00, 'a3' => 7.00],
        'far' => ['a2' => 9.00, 'a3' => 9.00],
    ];

    public function up(): void
    {
        // Each time a driver went to the door with an order, how it ended, and what the pharmacy is charged for it.
        if (! Schema::hasTable('order_attempts')) {
            Schema::create('order_attempts', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('order_id');
                $table->unsignedSmallInteger('number');
                $table->string('outcome', 16);
                $table->unsignedBigInteger('driver_id')->nullable();
                $table->unsignedBigInteger('recorded_by')->nullable();
                $table->decimal('charge', 10, 2)->nullable();
                $table->string('basis', 255)->nullable();
                $table->timestamp('created_at')->nullable();
                $table->unique(['order_id', 'number']);
            });
        }

        // Price tables saved before this: prices that are there stay; the new cells get the prices above.
        if (Schema::hasTable('plans') && Schema::hasColumn('plans', 'price_table')) {
            foreach (DB::table('plans')->whereNotNull('price_table')->get(['id', 'price_table']) as $plan) {
                $table = json_decode((string) $plan->price_table, true);
                if (! is_array($table) || ! is_array($table['nyc'] ?? null)) {
                    continue;
                }
                $before = $table;
                foreach (self::ADDED as $row => $cells) {
                    foreach ($cells as $cell => $price) {
                        if (! is_numeric($table[$row][$cell] ?? null)) {
                            $table[$row][$cell] = $price;
                        }
                    }
                }
                if ($table !== $before) {
                    DB::table('plans')->where('id', $plan->id)->update(['price_table' => json_encode($table)]);
                }
            }
        }
    }

    public function down(): void
    {
        // The added prices stay in the saved tables: the older code reads only the cells it knows.
        Schema::dropIfExists('order_attempts');
    }
};
