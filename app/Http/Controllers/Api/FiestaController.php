<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * HR Settings → Fiesta days (local holidays of a company / branch)
 *   GET    /hr/fiestas?year=     POST /hr/fiestas   PUT /hr/fiestas/{id}   DELETE /hr/fiestas/{id}
 * Worked on a work day of the shift = FIESTA pay rate (double) · rest day = not counted · not worked = absent, or file Fiesta Leave
 */
class FiestaController extends Controller
{
    const T = 'm_fiesta';

    public function index(Request $request)
    {
        $year = (int) ($request->query('year') ?: now('Asia/Manila')->year);
        return response()->json(DB::table(self::T . ' as F')->leftJoin('m_client_account as A', 'A.id', '=', 'F.company_caid')
            ->whereYear('F.fiesta_date', $year)->orderBy('F.fiesta_date')
            ->get(['F.*', 'A.trade_name as company']));
    }

    public function save(Request $request, ?int $id = null)
    {
        $d = $request->validate([
            'fiesta_date' => ['required', 'date'], 'name' => ['required', 'string', 'max:150'],
            'company_caid' => ['nullable', 'integer'], 'is_active' => ['boolean'],
        ]);
        $row = $d + ['is_active' => $d['is_active'] ?? true, 'updated_at' => now()];
        if ($id) DB::table(self::T)->where('id', $id)->update($row);
        else $id = DB::table(self::T)->insertGetId($row + ['created_at' => now()]);
        return response()->json(['message' => 'Fiesta saved. Recompute the payroll of that cut-off.', 'id' => $id]);
    }

    public function destroy(int $id)
    {
        DB::table(self::T)->where('id', $id)->delete();
        return response()->json(['message' => 'Fiesta removed.']);
    }
}
