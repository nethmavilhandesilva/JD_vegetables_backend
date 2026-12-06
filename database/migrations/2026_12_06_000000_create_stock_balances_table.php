<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stock Management page (bottom bar): goods bought from a supplier per item for a date range,
     * typed by hand, and a note on what is done with the remaining balance.
     * Same table as database/sql/2026_12_06_stock_balances.sql; only created when missing.
     */
    public function up()
    {
        if (Schema::hasTable('stock_balances')) {
            return;
        }
        Schema::create('stock_balances', function (Blueprint $table) {
            $table->id();
            $table->date('period_from');
            $table->date('period_to');
            $table->string('supplier_code', 50);
            $table->string('item_code', 50);
            $table->decimal('bought_weight', 12, 2)->nullable();
            $table->decimal('bought_packs', 12, 2)->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
            $table->unique(['period_from', 'period_to', 'supplier_code', 'item_code'], 'stock_balances_period_supplier_item_unique');
        });
    }

    public function down()
    {
        Schema::dropIfExists('stock_balances');
    }
};
