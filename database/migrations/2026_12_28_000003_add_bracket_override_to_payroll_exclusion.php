<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Payslip → click SSS / PhilHealth / Pag-IBIG → choose the bracket (amount) for this employee in this payroll */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('t_payroll_exclusion', function (Blueprint $t) {
            if (!Schema::hasColumn('t_payroll_exclusion', 'sss_bracket_id')) $t->unsignedBigInteger('sss_bracket_id')->nullable();
            if (!Schema::hasColumn('t_payroll_exclusion', 'phic_bracket_id')) $t->unsignedBigInteger('phic_bracket_id')->nullable();
            if (!Schema::hasColumn('t_payroll_exclusion', 'pagibig_ee')) $t->decimal('pagibig_ee', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('t_payroll_exclusion', function (Blueprint $t) {
            foreach (['sss_bracket_id', 'phic_bracket_id', 'pagibig_ee'] as $c) if (Schema::hasColumn('t_payroll_exclusion', $c)) $t->dropColumn($c);
        });
    }
};
