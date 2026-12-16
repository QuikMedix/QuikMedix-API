<?php

namespace Tests\Feature\Http\Controllers;

use App\Support\Money;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesAuthenticationSchema;
use Tests\TestCase;

/**
 * The paths here never reach Square: a refill that is refused before anything is charged.
 */
class BillingPaymentTest extends TestCase
{
    use CreatesAuthenticationSchema;

    private User $pharmacyAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAuthenticationSchema();
        Schema::table('users', function (Blueprint $table): void {
            $table->string('role')->default('user');
            $table->integer('isactive')->default(1);
            $table->integer('isblocked')->default(0);
            $table->integer('pharmacy_id')->nullable();
        });
        Schema::create('pharmacys', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('isactive')->default(1);
            $table->integer('isblocked')->default(0);
            $table->decimal('balance', 10, 2)->default(0);
            $table->string('copay_bill')->default('0');
            $table->string('balance_ban')->default('0');
        });
        Schema::create('pharmacy_payments', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('pharmacy_id');
            $table->integer('invoice_id')->nullable();
            $table->decimal('amount', 10, 2);
            $table->string('transaction_id')->nullable();
            $table->string('type');
        });
        Schema::create('payment_pharmacy_accounts', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('pharmacy_id');
            $table->string('type');
        });
        Redis::shouldReceive('get')->andReturn(null);
        Redis::shouldReceive('setex')->andReturn(true);

        $this->pharmacyAdmin = User::factory()->create(['role' => 'medic', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0]);
    }

    public function test_refills_must_be_a_positive_amount(): void
    {
        DB::table('pharmacys')->insert(['id' => 2, 'balance' => 0]);
        DB::table('payment_pharmacy_accounts')->insert(['pharmacy_id' => 2, 'type' => 'card']);

        foreach (['-50', 'abc', '0.50'] as $amount) {
            $this->actingAs($this->pharmacyAdmin)->post('/billing/2', ['refill-amount' => $amount])
                ->assertSessionHas('error', 'Enter a refill amount of at least $1.00.');
        }
        $this->assertSame(0, DB::table('pharmacy_payments')->count());
    }

    public function test_dollar_amounts_become_exact_cents(): void
    {
        $this->assertSame(29, Money::cents(0.29));
        $this->assertSame(1015, Money::cents('10.15'));
        $this->assertSame(100, Money::cents(1));
    }
}
