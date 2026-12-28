<?php

use App\Models\PayRate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Birthday / Fiesta Work on his REST DAY = like a regular holiday on a rest day:
 *  BDAY_RD, FIESTA_RD 2.60 (2.00 × 1.30) · their OT BDAY_RD_OT, FIESTA_RD_OT 3.38 (2.60 × 1.30) · editable in pay rates */
return new class extends Migration
{
    public function up(): void
    {
        $table = (new PayRate)->getTable();
        $cols = Schema::getColumnListing($table);
        foreach ([
            ['BDAY_RD', 'Birthday Work on a rest day (2.00 × 1.30)', 2.60], ['FIESTA_RD', 'Fiesta Work on a rest day (2.00 × 1.30)', 2.60],
            ['BDAY_RD_OT', 'Overtime on Birthday Work on a rest day (2.60 × 1.30)', 3.38], ['FIESTA_RD_OT', 'Overtime on Fiesta Work on a rest day (2.60 × 1.30)', 3.38],
        ] as [$code, $desc, $mult]) {
            if (DB::table($table)->where('code', $code)->exists()) continue;
            DB::table($table)->insert(array_intersect_key([
                'code' => $code, 'description' => $desc, 'multiplier' => $mult, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
            ], array_flip($cols)));
        }
    }

    public function down(): void
    {
        DB::table((new PayRate)->getTable())->whereIn('code', ['BDAY_RD', 'FIESTA_RD', 'BDAY_RD_OT', 'FIESTA_RD_OT'])->delete();
    }
};
