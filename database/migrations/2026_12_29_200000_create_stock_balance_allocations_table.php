<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stock Balances page: the remaining balance of a supplier + item can go to several shops
 * (e.g. 4 packs: 2 to one shop, 2 to another). One row per part, for the same period as
 * stock_balances. The shop / bill received / supplier gave typed before on stock_balances are
 * copied in as one part (quantity empty: to be filled in on the page).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('stock_balance_allocations')) {
            Schema::create('stock_balance_allocations', function (Blueprint $t) {
                $t->id();
                $t->date('period_from');
                $t->date('period_to');
                $t->string('supplier_code', 50);
                $t->string('item_code', 50);
                $t->decimal('quantity', 12, 2)->nullable();
                $t->string('shop_name', 150)->nullable();
                $t->string('bill_received_name', 150)->nullable();
                $t->string('supplier_gave', 150)->nullable();
                $t->timestamps();
                $t->index(['period_from', 'period_to', 'supplier_code', 'item_code'], 'sba_period_supplier_item');
            });
        }
        if (Schema::hasTable('stock_balances') && Schema::hasColumns('stock_balances', ['shop_name', 'bill_received_name', 'supplier_gave'])
            && DB::table('stock_balance_allocations')->count() === 0) {
            $old = DB::table('stock_balances')
                ->where(fn ($q) => $q->whereNotNull('shop_name')->orWhereNotNull('bill_received_name')->orWhereNotNull('supplier_gave'))
                ->get();
            foreach ($old as $s) {
                DB::table('stock_balance_allocations')->insert([
                    'period_from' => $s->period_from, 'period_to' => $s->period_to,
                    'supplier_code' => $s->supplier_code, 'item_code' => $s->item_code, 'quantity' => null,
                    'shop_name' => $s->shop_name, 'bill_received_name' => $s->bill_received_name, 'supplier_gave' => $s->supplier_gave,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_balance_allocations');
    }
};
