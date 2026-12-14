<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where a customer loan was typed in: 'page' (Old Customer Loans page), 'accounts'
     * (Accounts > Customers), null = saved before this column and not known.
     * Same change as database/sql/2026_12_14_customer_loan_source.sql; skipped when the column exists.
     */
    public function up()
    {
        if (!Schema::hasTable('customer_manual_loans') || Schema::hasColumn('customer_manual_loans', 'source')) {
            return;
        }
        Schema::table('customer_manual_loans', function (Blueprint $table) {
            $table->string('source', 20)->nullable();
        });

        // Only the page saves money received together with the loan
        if (Schema::hasTable('customer_bill_settlements')) {
            DB::table('customer_manual_loans')->whereNull('source')->whereExists(fn ($q) => $q->from('customer_bill_settlements as s')
                ->whereRaw("s.bill_key = CONCAT('loan|', customer_manual_loans.id)")
                ->whereRaw('ABS(TIMESTAMPDIFF(SECOND, s.created_at, customer_manual_loans.created_at)) <= 1'))
                ->update(['source' => 'page']);
        }
        // Made before the page existed, or saved with a ref no / worker name (the page has no such boxes;
        // a loan edited later may have got them in Accounts, so it stays unknown)
        $saved = fn ($q) => $q->whereNotNull('ref_no')->when(Schema::hasColumn('customer_manual_loans', 'worker_name'), fn ($w) => $w->orWhereNotNull('worker_name'));
        DB::table('customer_manual_loans')->whereNull('source')
            ->where(fn ($q) => $q->where('created_at', '<', '2026-11-30 06:20:00')
                ->orWhere(fn ($w) => $w->whereColumn('created_at', 'updated_at')->where($saved)))
            ->update(['source' => 'accounts']);
    }

    public function down()
    {
        // Column is kept: it holds loan data.
    }
};
