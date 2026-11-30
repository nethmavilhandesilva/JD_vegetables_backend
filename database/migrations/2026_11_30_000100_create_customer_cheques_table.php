<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cheques entered from Accounts -> Cheques. Same table as
     * database/sql/2026_11_30_customer_cheques.sql; only created when missing.
     */
    public function up()
    {
        if (Schema::hasTable('customer_cheques')) {
            return;
        }
        Schema::create('customer_cheques', function (Blueprint $table) {
            $table->id();
            $table->string('customer_code', 50)->index();
            $table->date('received_date');
            $table->date('cheque_date')->index();
            $table->decimal('amount', 14, 2);
            $table->string('payment_option', 10)->comment('cash = get cash, bank = deposit in bank');
            $table->string('given_to');
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('customer_cheques');
    }
};
