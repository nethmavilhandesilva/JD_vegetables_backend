<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Loan Management Board: a farmer loan is settled on the same record (Settle button).
 * settled_amount = how much of the loan has been settled so far (NULL = nothing yet).
 * When it reaches the loan amount the record's status becomes 'settled'.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('income_expenses') && !Schema::hasColumn('income_expenses', 'settled_amount')) {
            Schema::table('income_expenses', function (Blueprint $t) {
                $t->decimal('settled_amount', 15, 2)->nullable()->comment('farmer loan: amount settled so far');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('income_expenses') && Schema::hasColumn('income_expenses', 'settled_amount')) {
            Schema::table('income_expenses', fn (Blueprint $t) => $t->dropColumn('settled_amount'));
        }
    }
};
