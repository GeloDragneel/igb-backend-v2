<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HR → PO and Insurance (both go into the payroll)
 *   t_employee_po          one PO: employee · date · type allowance (added to the pay) | utang (deducted) · amount · remarks
 *                          → in the payroll whose period has its date
 *   t_employee_insurance   employee · description · amount a month · term (months) from the start month
 *                          · dividend none (employee pays all) | half (company pays half) · cut-off that deducts it (null = every cut-off)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('t_employee_po')) {
            Schema::create('t_employee_po', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('employee_id')->index();
                $t->date('po_date')->index();
                $t->string('type', 20);                          // allowance | utang
                $t->decimal('amount', 12, 2);
                $t->string('remarks', 255)->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamps();
            });
        }
        if (!Schema::hasTable('t_employee_insurance')) {
            Schema::create('t_employee_insurance', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('employee_id')->index();
                $t->string('description', 150);
                $t->decimal('amount', 12, 2);                    // a month
                $t->unsignedSmallInteger('term_months');
                $t->date('start_date');                          // first month deducted
                $t->string('dividend', 10)->default('none');     // none | half
                $t->unsignedBigInteger('cutoff_id')->nullable(); // null = every cut-off (the month's amount split)
                $t->boolean('is_active')->default(true);
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('t_employee_po');
        Schema::dropIfExists('t_employee_insurance');
    }
};
