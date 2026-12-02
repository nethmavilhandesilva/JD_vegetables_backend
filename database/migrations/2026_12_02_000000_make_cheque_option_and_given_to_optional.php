<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Accounts -> Cheques: "Cash or Bank" and "Given To" are filled in later from the table, so a
     * new cheque has neither. Existing values are kept. Same change as
     * database/sql/2026_12_02_cheques_optional_columns.sql.
     */
    public function up()
    {
        if (!Schema::hasTable('customer_cheques')) {
            return;
        }
        Schema::table('customer_cheques', function (Blueprint $table) {
            $table->string('payment_option', 10)->nullable()->comment('cash = get cash, bank = deposit in bank')->change();
            $table->string('given_to')->nullable()->change();
        });
    }

    public function down()
    {
        // Not made required again: cheques entered since may have no value in these columns.
    }
};
