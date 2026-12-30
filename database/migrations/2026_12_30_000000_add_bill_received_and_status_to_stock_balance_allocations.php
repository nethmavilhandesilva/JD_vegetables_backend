<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stock Balances page: "Bill Received" is a date and an amount, "Status" is Pending or Paid
 * (one per shop part).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('stock_balance_allocations')) {
            return;
        }
        Schema::table('stock_balance_allocations', function (Blueprint $t) {
            if (!Schema::hasColumn('stock_balance_allocations', 'bill_received_date')) {
                $t->date('bill_received_date')->nullable();
            }
            if (!Schema::hasColumn('stock_balance_allocations', 'bill_received_amount')) {
                $t->decimal('bill_received_amount', 12, 2)->nullable();
            }
            if (!Schema::hasColumn('stock_balance_allocations', 'status')) {
                $t->string('status', 20)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('stock_balance_allocations')) {
            return;
        }
        Schema::table('stock_balance_allocations', function (Blueprint $t) {
            foreach (['bill_received_date', 'bill_received_amount', 'status'] as $c) {
                if (Schema::hasColumn('stock_balance_allocations', $c)) {
                    $t->dropColumn($c);
                }
            }
        });
    }
};
