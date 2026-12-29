<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// HR → Insurance: payments made outside the payroll (one row per payment, for one month of the term)
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('t_employee_insurance_payment')) return;
        Schema::create('t_employee_insurance_payment', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('insurance_id')->index();
            $t->date('month');                                   // first day of the month it pays
            $t->decimal('amount', 14, 2);
            $t->date('paid_date');
            $t->string('or_number', 50)->nullable();
            $t->string('remarks', 255)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['insurance_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('t_employee_insurance_payment');
    }
};
