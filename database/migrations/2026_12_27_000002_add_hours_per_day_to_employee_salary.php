<?php

use App\Models\EmployeeSalary;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** salary rate: hours per day (8, 9 …) · hourly rate = daily rate ÷ hours_per_day */
return new class extends Migration
{
    public function up(): void
    {
        $table = (new EmployeeSalary)->getTable();
        if (!Schema::hasColumn($table, 'hours_per_day')) {
            Schema::table($table, fn (Blueprint $t) => $t->decimal('hours_per_day', 4, 2)->default(8));
        }
    }

    public function down(): void
    {
        $table = (new EmployeeSalary)->getTable();
        if (Schema::hasColumn($table, 'hours_per_day')) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('hours_per_day'));
        }
    }
};
