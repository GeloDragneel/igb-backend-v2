<?php

use App\Models\EmployeeSalary;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Salary rate:
 *   exempt_sss / exempt_philhealth / exempt_pagibig = the company pays the employee share (not deducted)
 *   t_employee_salary_allowance = allowances of the rate (meal, fuel, transportation …), amount per payroll, cutoff_id null = every cut-off
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = (new EmployeeSalary)->getTable();
        Schema::table($table, function (Blueprint $t) use ($table) {
            foreach (['exempt_sss', 'exempt_philhealth', 'exempt_pagibig'] as $c) {
                if (!Schema::hasColumn($table, $c)) $t->boolean($c)->default(false);
            }
        });

        if (!Schema::hasTable('t_employee_salary_allowance')) {
            Schema::create('t_employee_salary_allowance', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('salary_id')->index();
                $t->unsignedBigInteger('employee_id')->index();
                $t->string('name', 50);
                $t->decimal('amount', 12, 2)->default(0);
                $t->unsignedBigInteger('cutoff_id')->nullable();   // null = every cut-off
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('t_employee_salary_allowance');
        $table = (new EmployeeSalary)->getTable();
        Schema::table($table, function (Blueprint $t) use ($table) {
            foreach (['exempt_sss', 'exempt_philhealth', 'exempt_pagibig'] as $c) {
                if (Schema::hasColumn($table, $c)) $t->dropColumn($c);
            }
        });
    }
};
