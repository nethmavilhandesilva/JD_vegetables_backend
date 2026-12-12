<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Accounts > Suppliers: money paid for the supplier bills.
     * Same table as database/sql/2026_12_14_supplier_bill_settlements.sql; only created when missing.
     */
    public function up()
    {
        if (Schema::hasTable('supplier_bill_settlements')) {
            return;
        }
        Schema::create('supplier_bill_settlements', function (Blueprint $table) {
            $table->id();
            $table->string('supplier_code', 50)->index();
            $table->string('bill_no', 50)->nullable()->index(); // null: paid without a bill
            $table->date('bill_date')->nullable();
            $table->decimal('amount', 14, 2)->default(0);
            $table->decimal('adjustment', 14, 2)->default(0); // balance changed by hand
            $table->date('paid_date');
            $table->string('note', 255)->nullable();
            $table->boolean('from_credit')->default(false);
            $table->boolean('closes_bill')->default(false);
            $table->string('batch', 36)->nullable()->index(); // rows saved by one payment
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('supplier_bill_settlements');
    }
};
