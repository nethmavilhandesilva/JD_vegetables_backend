<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stock Balances page (bottom bar): the remaining balance of a supplier + item is sold in another
 * shop. Typed on the page and saved on the same stock_balances row:
 *   shop_name           the shop the balance went to
 *   bill_received_name  who received the bill
 *   supplier_gave       what the supplier gave
 */
return new class extends Migration
{
    private const COLUMNS = ['shop_name', 'bill_received_name', 'supplier_gave'];

    public function up(): void
    {
        if (!Schema::hasTable('stock_balances')) {
            return;
        }
        Schema::table('stock_balances', function (Blueprint $t) {
            foreach (self::COLUMNS as $c) {
                if (!Schema::hasColumn('stock_balances', $c)) {
                    $t->string($c, 150)->nullable();
                }
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('stock_balances')) {
            return;
        }
        $have = array_values(array_filter(self::COLUMNS, fn ($c) => Schema::hasColumn('stock_balances', $c)));
        if ($have) {
            Schema::table('stock_balances', fn (Blueprint $t) => $t->dropColumn($have));
        }
    }
};
