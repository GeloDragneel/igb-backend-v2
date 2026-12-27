<?php

use App\Models\PayRate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Overtime on a filed Birthday / Fiesta Work day: BDAY_OT, FIESTA_OT = 2.60 (2.00 × 1.30, like regular holiday OT) · editable in pay rates */
return new class extends Migration
{
    public function up(): void
    {
        $table = (new PayRate)->getTable();
        $cols = Schema::getColumnListing($table);
        foreach ([['BDAY_OT', 'Overtime on Birthday Work (2.00 × 1.30)'], ['FIESTA_OT', 'Overtime on Fiesta Work (2.00 × 1.30)']] as [$code, $desc]) {
            if (DB::table($table)->where('code', $code)->exists()) continue;
            DB::table($table)->insert(array_intersect_key([
                'code' => $code, 'description' => $desc, 'multiplier' => 2.60, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
            ], array_flip($cols)));
        }
    }

    public function down(): void
    {
        DB::table((new PayRate)->getTable())->whereIn('code', ['BDAY_OT', 'FIESTA_OT'])->delete();
    }
};
