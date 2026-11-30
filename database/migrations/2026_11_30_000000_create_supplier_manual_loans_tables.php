<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Accounts > Suppliers > Supplier Loans: loans typed in by hand and the money received for them.
     * Same tables as database/sql/2026_11_30_supplier_manual_loans.sql; only created when missing.
     */
    public function up()
    {
        if (!Schema::hasTable('supplier_manual_loans')) {
            Schema::create('supplier_manual_loans', function (Blueprint $table) {
                $table->id();
                $table->string('supplier_code', 50)->index();
                $table->date('loan_date');
                $table->string('bill_no', 50)->nullable();
                $table->decimal('amount', 14, 2);
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('supplier_manual_loan_settlements')) {
            Schema::create('supplier_manual_loan_settlements', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('loan_id')->index();
                $table->decimal('amount', 14, 2);
                $table->date('received_date');
                $table->string('note', 255)->nullable();
                $table->boolean('closes_loan')->default(false);
                $table->timestamps();
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('supplier_manual_loan_settlements');
        Schema::dropIfExists('supplier_manual_loans');
    }
};
