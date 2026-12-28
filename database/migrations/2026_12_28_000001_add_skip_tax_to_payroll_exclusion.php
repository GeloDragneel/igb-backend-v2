<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Payslip → "Deduct in this payroll · this employee only" → Withholding tax checkbox */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('t_payroll_exclusion', 'skip_tax')) {
            Schema::table('t_payroll_exclusion', fn (Blueprint $t) => $t->boolean('skip_tax')->default(false)->after('skip_pagibig'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('t_payroll_exclusion', 'skip_tax')) Schema::table('t_payroll_exclusion', fn (Blueprint $t) => $t->dropColumn('skip_tax'));
    }
};
