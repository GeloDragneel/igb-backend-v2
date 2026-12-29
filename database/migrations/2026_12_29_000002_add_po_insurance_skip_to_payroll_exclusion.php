<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Payslip → "Deduct in this payroll": PO / insurance records not deducted for now
return new class extends Migration {
    public function up(): void
    {
        Schema::table('t_payroll_exclusion', function (Blueprint $t) {
            if (!Schema::hasColumn('t_payroll_exclusion', 'skip_po_ids')) $t->json('skip_po_ids')->nullable();
            if (!Schema::hasColumn('t_payroll_exclusion', 'skip_insurance_ids')) $t->json('skip_insurance_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('t_payroll_exclusion', function (Blueprint $t) {
            $t->dropColumn(['skip_po_ids', 'skip_insurance_ids']);
        });
    }
};
