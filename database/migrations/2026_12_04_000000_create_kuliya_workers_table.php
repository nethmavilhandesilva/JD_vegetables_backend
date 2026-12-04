<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Today's Bag Cost window: the workers sharing a day's bag cost and their salaries.
     * Same table as database/sql/2026_12_04_kuliya_workers.sql; only created when missing.
     */
    public function up()
    {
        if (Schema::hasTable('kuliya_workers')) {
            return;
        }
        Schema::create('kuliya_workers', function (Blueprint $table) {
            $table->id();
            $table->date('work_date')->index();
            $table->string('name', 100);
            $table->decimal('salary', 12, 2)->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('kuliya_workers');
    }
};
