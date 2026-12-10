<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<string, array<string, string>> a column and how it is made, by table */
    private const array COLUMNS = [
        'plans' => [
            // The delivery prices by destination and service, as JSON; and whether the plan's pharmacies are priced by them.
            'price_table' => 'text',
            'price_table_active' => 'boolean',
            'price_table_by' => 'unsignedBigInteger',
            'price_table_at' => 'timestamp',
        ],
        'orders' => [
            // The delivery fee quoted for the order and what it was worked out from, kept so that the saved price is the quoted one.
            'quote_fee' => 'decimal',
            'quote_zone' => 'string8',
            'quote_miles' => 'miles',
            'quote_key' => 'string40',
            'quote_basis' => 'string255',
        ],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $name => $columns) {
            foreach ($columns as $column => $kind) {
                if (Schema::hasTable($name) && ! Schema::hasColumn($name, $column)) {
                    Schema::table($name, function (Blueprint $table) use ($column, $kind): void {
                        match ($kind) {
                            'text' => $table->text($column)->nullable(),
                            'boolean' => $table->boolean($column)->default(false),
                            'unsignedBigInteger' => $table->unsignedBigInteger($column)->nullable(),
                            'timestamp' => $table->timestamp($column)->nullable(),
                            'decimal' => $table->decimal($column, 10, 2)->nullable(),
                            'miles' => $table->decimal($column, 10, 4)->nullable(),
                            'string8' => $table->string($column, 8)->nullable(),
                            'string40' => $table->string($column, 40)->nullable(),
                            'string255' => $table->string($column, 255)->nullable(),
                        };
                    });
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $name => $columns) {
            foreach (array_keys($columns) as $column) {
                if (Schema::hasTable($name) && Schema::hasColumn($name, $column)) {
                    Schema::table($name, fn (Blueprint $table) => $table->dropColumn($column));
                }
            }
        }
    }
};
