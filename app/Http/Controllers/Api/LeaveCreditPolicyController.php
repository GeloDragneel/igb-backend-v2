<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeLeaveCredit;
use App\Models\LeaveType;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * POST /hr/leave-credits/generate   { year }
 * Leave credits from the memo "Annual Employee Leave Benefits" (January 4, 2025):
 *   1. Birthday Leave           1 day · every active employee
 *   2. Service Incentive Leave  5 days · REGULAR employees only · not convertible to cash
 *   4. Fiesta Leave             1 day · every active employee (file it when he takes the fiesta off)
 *   3. Extra Leave              by completed years of service on January 1 of the year (from Contract start):
 *                               1 yr 5 · 2 yrs 10 · 3 yrs 15 · 4 yrs 20 · 5 yrs and up 25 · under 1 year: none
 * An employee who already has a credit of that leave type for that year is NOT given it again (nothing is changed).
 */
class LeaveCreditPolicyController extends Controller
{
    /** [code, name, matches an existing type by name, is_convertible] */
    const TYPES = [
        'birthday' => ['BL', 'Birthday Leave', '/birth(day)? leave/i', false],
        'sil'      => ['SIL', 'Service Incentive Leave', '/service\s*incentive|^sil$/i', false],
        'extra'    => ['EL', 'Extra Leave', '/extra/i', false],
        'fiesta'   => ['FL', 'Fiesta Leave', '/fiesta leave/i', false],
    ];

    public function generate(Request $request)
    {
        $d = $request->validate(['year' => ['required', 'integer', 'min:2000', 'max:2100']]);
        $year = (int) $d['year'];
        $jan1 = CarbonImmutable::create($year, 1, 1);
        $types = $this->types();
        $regular = $this->regularStatusIds();
        $me = (int) ($request->user()->employee_id ?? 0) ?: null;

        $made = 0; $kept = 0; $none = 0; $byType = ['birthday' => 0, 'sil' => 0, 'extra' => 0, 'fiesta' => 0];
        DB::transaction(function () use ($year, $jan1, $types, $regular, $me, &$made, &$kept, &$none, &$byType) {
            foreach (Employee::query()->where('is_active', 1)->get(['id', 'employment_stat_id', 'date_contact', 'created_at']) as $e) {
                $start = $e->date_contact ? CarbonImmutable::parse($e->date_contact) : null;
                $years = $start && $start->lessThan($jan1) ? (int) $start->diffInYears($jan1) : 0;
                $want = [
                    'birthday' => 1,
                    'sil'      => in_array((int) $e->employment_stat_id, $regular, true) ? 5 : 0,
                    'extra'    => $years >= 5 ? 25 : $years * 5,
                    'fiesta'   => 1,
                ];
                foreach ($want as $key => $days) {
                    if ($days <= 0) { $none++; continue; }
                    $typeId = $types[$key]->id;
                    // already has this leave for the year → not given again
                    if (EmployeeLeaveCredit::query()->where('employee_id', $e->id)->where('leave_type_id', $typeId)->where('year', $year)->exists()) { $kept++; continue; }
                    EmployeeLeaveCredit::create(['employee_id' => $e->id, 'leave_type_id' => $typeId, 'year' => $year, 'allowed_days' => $days, 'carried_over' => 0, 'created_by' => $me]);
                    $made++; $byType[$key]++;
                }
            }
        });

        return response()->json([
            'message' => "{$year} leave credits: {$made} given (Birthday {$byType['birthday']} · SIL {$byType['sil']} · Extra {$byType['extra']} · Fiesta {$byType['fiesta']}), {$kept} already had them and were not changed.",
            'made' => $made, 'kept' => $kept,
        ]);
    }

    /** the 3 leave types: an existing one with the same name / code, else made here */
    private function types(): array
    {
        $all = LeaveType::query()->get();
        $out = [];
        foreach (self::TYPES as $key => [$code, $name, $re, $convertible]) {
            $t = $all->first(fn ($x) => strcasecmp((string) $x->code, $code) === 0) ?? $all->first(fn ($x) => preg_match($re, (string) $x->name));
            if (!$t) {
                $t = LeaveType::create(['code' => $code, 'name' => $name, 'is_paid' => true, 'default_days' => 0,
                    'is_convertible' => $convertible, 'requires_attachment' => false, 'is_active' => true]);
            }
            $out[$key] = $t;
        }
        return $out;
    }

    /** m_employment_status ids whose name says REGULAR (not "non-regular") */
    private function regularStatusIds(): array
    {
        $table = 'm_employment_status';
        if (!Schema::hasTable($table)) return [];
        $cols = Schema::getColumnListing($table);
        $pk = in_array('id', $cols, true) ? 'id' : $cols[0];
        $label = collect(['name', 'description', 'status', 'employment_status', 'emp_status'])->first(fn ($c) => in_array($c, $cols, true));
        if (!$label) return [];
        return DB::table($table)->get([$pk, $label])
            ->filter(fn ($r) => preg_match('/regular/i', (string) $r->{$label}) && !preg_match('/non|ir\s*regular/i', (string) $r->{$label}))
            ->map(fn ($r) => (int) $r->{$pk})->values()->all();
    }
}