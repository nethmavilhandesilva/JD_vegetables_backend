<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Accounts > Customers: worker name of a loan typed in by hand. Same change as
     * database/sql/2026_12_13_customer_loan_worker_name.sql; skipped when the column exists.
     */
    public function up()
    {
        if (!Schema::hasTable('customer_manual_loans') || Schema::hasColumn('customer_manual_loans', 'worker_name')) {
            return;
        }
        Schema::table('customer_manual_loans', function (Blueprint $table) {
            $table->string('worker_name', 100)->nullable();
        });
    }

    public function down()
    {
        // Column is kept: it holds loan data.
    }
};
