<?php

use App\Models\LeaveType;
use App\Models\PayRate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Birthday / Fiesta pay
 *   m_fiesta            the fiesta days (local) · company_caid null = every company / branch
 *   leave types BW "Birthday Work", FW "Fiesta Work" (no credit needed) · filed in Manage Leave → File leave, approved + worked → double pay
 *   pay rates BDAY, FIESTA = 2.00 (filed Birthday / Fiesta Work + worked on a work day = double pay) · editable in HR Settings → pay rates
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('m_fiesta')) {
            Schema::create('m_fiesta', function (Blueprint $t) {
                $t->id();
                $t->date('fiesta_date')->index();
                $t->string('name', 150);
                $t->unsignedBigInteger('company_caid')->nullable()->index();   // null = all
                $t->boolean('is_active')->default(true);
                $t->timestamps();
            });
        }
        $table = (new PayRate)->getTable();
        $cols = Schema::getColumnListing($table);
        foreach ([['BDAY', 'Birthday · worked on a work day (double pay)'], ['FIESTA', 'Fiesta · worked on a work day (double pay)']] as [$code, $desc]) {
            if (DB::table($table)->where('code', $code)->exists()) continue;
            DB::table($table)->insert(array_intersect_key([
                'code' => $code, 'description' => $desc, 'multiplier' => 2.00, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
            ], array_flip($cols)));
        }
        $lt = (new LeaveType)->getTable();
        $lcols = Schema::getColumnListing($lt);
        foreach ([['BW', 'Birthday Work'], ['FW', 'Fiesta Work']] as [$code, $name]) {
            if (DB::table($lt)->where('code', $code)->exists()) continue;
            DB::table($lt)->insert(array_intersect_key([
                'code' => $code, 'name' => $name, 'is_paid' => 0, 'default_days' => 0, 'is_convertible' => 0,
                'requires_attachment' => 0, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
            ], array_flip($lcols)));
        }
    }

    public function down(): void
    {
        DB::table((new LeaveType)->getTable())->whereIn('code', ['BW', 'FW'])->delete();
        Schema::dropIfExists('m_fiesta');
        DB::table((new PayRate)->getTable())->whereIn('code', ['BDAY', 'FIESTA'])->delete();
    }
};
