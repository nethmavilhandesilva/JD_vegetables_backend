<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Accounts > Customers: bill balance changed by hand. Same change as
     * database/sql/2026_12_12_customer_settlement_adjustment.sql; skipped when the column exists.
     */
    public function up()
    {
        if (!Schema::hasTable('customer_bill_settlements') || Schema::hasColumn('customer_bill_settlements', 'adjustment')) {
            return;
        }
        Schema::table('customer_bill_settlements', function (Blueprint $table) {
            $table->decimal('adjustment', 14, 2)->default(0);
        });
    }

    public function down()
    {
        // Column is kept: it holds settlement data.
    }
};
