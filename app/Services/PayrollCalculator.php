<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\ContributionSetting;
use App\Models\Employee;
use App\Models\EmployeeBank;
use App\Models\EmployeeSalary;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\LendingLoan;
use App\Models\NightDiffSetting;
use App\Models\Overtime;
use App\Models\PayRate;
use App\Models\PhicBracket;
use App\Models\SssBracket;
use App\Models\PayrollItem;
use App\Models\PayrollExclusion;
use App\Models\PayrollItemLine;
use App\Models\PayrollCutoff;
use App\Models\PayrollRun;
use App\Models\WithholdingTax;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Payroll computations — Philippine rules, Philippine time.
 *
 *   rate      : the employee's default approved salary on the cut-off end (t_employee_salary), else m_employee.salary_day / salary_month
 *               monthly ↔ daily: daily = monthly × 12 ÷ work days per year (313 by default)
 *               hourly = daily ÷ shift paid hours (8)
 *   basic     : monthly-paid → monthly ÷ 2 per semi-monthly cut-off (− absences, late, undertime)
 *               daily-paid   → days worked × daily (+ paid leave days, + unworked regular holidays)
 *   premiums  : worked hours on rest day / special / regular holiday × hourly × (multiplier − 1)   (m_pay_rate)
 *   overtime  : approved OT hours × hourly × multiplier (REG_OT 1.25, RD_OT 1.69 … · on a Birthday / Fiesta Work day BDAY_OT / FIESTA_OT 2.60)
 *   night diff: night minutes ÷ 60 × hourly × ND rate (10%)
 *   SSS / PhilHealth / Pag-IBIG: monthly amounts from m_contribution_setting × the run's share (cut-off setting: none / half / whole)
 *   tax       : (gross − allowance − employee contributions) through m_withholding_tax for the run's frequency
 *   loans     : unpaid lending dues up to the pay date's half-month (15th / month end) (deduction mode = payroll), never more than the net pay
 *
 * compute() can be run again while the run is draft / computed; approve() posts the loan payments and locks the attendance.
 */
class PayrollCalculator
{
    const TZ = 'Asia/Manila';

    public function __construct(private LendingCalculator $lending, private AttendanceCalculator $attendance)
    {
    }

    /* ---------------- contributions + tax ---------------- */

    /** monthly SSS / PhilHealth / Pag-IBIG of a monthly salary → [ee, er, ec] per type */
    /**
     * $monthly   : the monthly rate (Pag-IBIG and the formula fallback)
     * $bracketOn : the amount the SSS / PhilHealth bracket is looked up with — payroll passes the GROSS PAY of the cut-off
     */
    public function contributions(float $monthly, string $date, ?float $bracketOn = null): array
    {
        $out = [];
        foreach (['SSS', 'PHILHEALTH', 'PAGIBIG'] as $type) {
            $s = ContributionSetting::inForce($type, $date);
            if (!$s || $monthly <= 0) { $out[$type] = ['ee' => 0.0, 'er' => 0.0, 'ec' => 0.0, 'base' => 0.0]; continue; }
            $floor = (float) $s->salary_floor;
            $ceiling = $s->salary_ceiling !== null ? (float) $s->salary_ceiling : INF;
            $base = min(max($monthly, $floor), $ceiling);
            if ($type === 'SSS' && (float) $s->bracket_step > 0) {          // monthly salary credit: nearest step
                $step = (float) $s->bracket_step;
                $base = min(max(floor($monthly / $step + 0.5) * $step, $floor), $ceiling);
            }
            if ($type === 'PAGIBIG') $base = min($monthly, $ceiling);
            $eeRate = ($s->low_salary_limit !== null && $monthly <= (float) $s->low_salary_limit && $s->low_ee_rate !== null)
                ? (float) $s->low_ee_rate : (float) $s->ee_rate;
            $ec = 0.0;
            if ($type === 'SSS' && $s->ec_threshold !== null) $ec = $base < (float) $s->ec_threshold ? (float) $s->ec_low : (float) $s->ec_high;
            $out[$type] = ['ee' => round($base * $eeRate, 2), 'er' => round($base * (float) $s->er_rate, 2), 'ec' => round($ec, 2), 'base' => $base];
        }

        // SSS and PhilHealth: the bracket tables (m_sss_bracket / m_phic_bracket) win when the amount has a bracket
        $on = $bracketOn ?? $monthly;
        if ($bracketOn !== null && $on <= 0) {
            $out['SSS'] = $out['PHILHEALTH'] = ['ee' => 0.0, 'er' => 0.0, 'ec' => 0.0, 'base' => 0.0];
            return $out;
        }
        if ($on > 0 && ($b = $this->bracket(SssBracket::class, $on))) {
            $out['SSS'] = ['ee' => (float) $b->ee, 'er' => (float) $b->er, 'ec' => (float) $b->ec, 'base' => (float) $b->mo_sal_credit, 'bracket' => $b->bracket_code];
        }
        if ($on > 0 && ($b = $this->bracket(PhicBracket::class, $on))) {
            $out['PHILHEALTH'] = ['ee' => (float) $b->ps, 'er' => (float) $b->es, 'ec' => 0.0, 'base' => (float) $b->mo_sal_credit, 'bracket' => $b->bracket_code];
        }
        return $out;
    }

    /** the bracket of a monthly salary (null when the table is not there yet) */
    private function bracket(string $model, float $monthly): ?object
    {
        static $has = [];
        $table = (new $model)->getTable();
        $has[$table] ??= \Illuminate\Support\Facades\Schema::hasTable($table);
        return $has[$table] ? $model::forSalary($monthly) : null;
    }

    /** withholding tax of a taxable compensation for a frequency */
    public function withholdingTax(float $taxable, string $frequency, string $date): float
    {
        if ($taxable <= 0) return 0.0;
        $effective = WithholdingTax::query()->where('frequency', $frequency)->where('effective_from', '<=', $date)->max('effective_from');
        if (!$effective) return 0.0;
        $b = WithholdingTax::query()->where('frequency', $frequency)->where('effective_from', $effective)
            ->where('compensation_from', '<=', $taxable)->orderByDesc('compensation_from')->first();
        return $b ? round((float) $b->base_tax + ($taxable - (float) $b->compensation_from) * (float) $b->rate_over, 2) : 0.0;
    }

    /* ---------------- run ---------------- */

    /** compute (or re-compute) every active employee of a run */
    public function compute(PayrollRun $run, ?array $employeeIds = null): PayrollRun
    {
        if (!in_array($run->status, ['draft', 'computed'], true)) throw new RuntimeException('Only a draft / computed payroll can be computed.');
        $employees = Employee::query()->where('is_active', 1)->when($employeeIds, fn ($q) => $q->whereIn('id', $employeeIds))->get();

        // not approved yet: always use the cut-off's CURRENT setting (SSS / PhilHealth / Pag-IBIG share, loan dues)
        if ($run->cutoff_id && ($cut = PayrollCutoff::find($run->cutoff_id))) {
            $run->update([
                'sss_share' => $cut->sss_share, 'philhealth_share' => $cut->philhealth_share, 'pagibig_share' => $cut->pagibig_share,
                'deduct_loans' => (bool) $cut->deduct_loans,
            ]);
            $run->refresh();
        }

        DB::transaction(function () use ($run, $employees) {
            // items are updated in place (same id), so an open payslip / list never points to a deleted row
            foreach ($employees as $e) $this->computeEmployee($run, $e);
            $run->update([
                'status'           => 'computed',
                'total_gross'      => round((float) $run->items()->sum('gross_pay'), 2),
                'total_deductions' => round((float) $run->items()->sum('total_deductions'), 2),
                'total_net'        => round((float) $run->items()->sum('net_pay'), 2),
            ]);
        });
        return $run->fresh();
    }

    public function computeEmployee(PayrollRun $run, Employee $e): PayrollItem
    {
        $from = CarbonImmutable::parse($run->period_from, self::TZ)->toDateString();
        $to = CarbonImmutable::parse($run->period_to, self::TZ)->toDateString();
        $semi = $run->frequency === 'semi_monthly';
        $perMonth = $semi ? 2 : ($run->frequency === 'weekly' ? 52 / 12 : 1);

        // rate
        $salary = EmployeeSalary::defaultFor($e->id, $to);
        $type = $salary?->salary_type ?? ((float) $e->salary_month > 0 ? 'monthly' : 'daily');
        $daysPerYear = (float) ($salary?->work_days_per_year ?? 313) ?: 313;
        $monthly = (float) ($salary?->monthly_rate ?? $e->salary_month ?? 0);
        $daily = (float) ($salary?->daily_rate ?? $e->salary_day ?? 0);
        if ($type === 'monthly' && $daily <= 0) $daily = round($monthly * 12 / $daysPerYear, 2);
        if ($type === 'daily' && $monthly <= 0) $monthly = round($daily * $daysPerYear / 12, 2);
        $shift = $this->attendance->shiftOf($e);
        // $paidHours = (float) ($shift?->paid_hours ?? 8) ?: 8;
        // hourly = daily ÷ the salary rate's hours per day (e.g. 9) · no hours on the rate → the shift's paid hours (8)
        $paidHours = (float) ($salary?->hours_per_day ?? 0) ?: ((float) ($shift?->paid_hours ?? 8) ?: 8);
        $hourly = round($daily / $paidHours, 4);
        $perMinute = $hourly / 60;

        $rates = PayRate::map();
        $lines = [];
        $line = function (string $kind, string $code, string $desc, float $amount, ?float $qty = null, ?float $rate = null, ?string $refType = null, ?int $refId = null) use (&$lines) {
            if (abs($amount) < 0.005) return;
            $lines[] = compact('kind', 'code', 'amount', 'qty', 'rate', 'refType', 'refId') + ['description' => $desc];
        };

        // attendance of the cut-off
        $att = Attendance::query()->where('employee_id', $e->id)->whereBetween('work_date', [$from, $to])->get();
        $worked = $att->filter(fn ($a) => $a->worked_minutes > 0);
        // BIRTHDAY / FIESTA WORK: FILED + APPROVED in Manage Leave → File leave (type BW "Birthday Work" / FW "Fiesta Work"),
        //   and he really worked (work day or rest day) → SAME AS A REGULAR HOLIDAY:
        //     the day = 1 full day (daily rate) whatever hours he worked + premium = hours worked × hourly × (rate − 1)   (BDAY / FIESTA 2.00)
        //     not a day present · no late / undertime that day · no rest-day premium · not filed / not approved → normal pay
        //   day off → file BL "Birthday Leave" / FL "Fiesta Leave" (paid leave from the credit, handled with the other paid leave above)
        $filedWork = [];                                                                // date → BDAY | FIESTA
        foreach (LeaveRequest::query()->with('leaveType')->where('employee_id', $e->id)->where('status', 'approved')
                     ->where('date_from', '<=', $to)->where('date_to', '>=', $from)->get() as $l) {
            $c = strtoupper((string) $l->leaveType?->code);
            if (!in_array($c, ['BW', 'FW'], true)) continue;
            for ($d = CarbonImmutable::parse($l->date_from); $d->lessThanOrEqualTo(CarbonImmutable::parse($l->date_to)); $d = $d->addDay()) {
                $key = $d->toDateString();
                if ($key < $from || $key > $to) continue;
                if (($filedWork[$key] ?? null) === 'BDAY') continue;                    // both on one day → paid once (birthday)
                $filedWork[$key] = $c === 'BW' ? 'BDAY' : 'FIESTA';
            }
        }
        $bfDay = fn ($a) => isset($filedWork[$a->work_date->format('Y-m-d')]) && in_array($a->day_type, ['regular', 'rest_day'], true);
        // days present: a day with time worked counts 1 (half day 0.5) · late / undertime are deducted by the minute below
        //   REST DAY work is NOT a day present: it is paid by the HOURS worked (rest-day / birthday / fiesta rate) below
        $daysWorked = round($worked->filter(fn ($a) => $a->day_type !== 'rest_day' && !$bfDay($a))->sum(fn ($a) => $a->status === 'half_day' ? 0.5 : 1), 2);
        // late / undertime / overbreak: only on a WORK DAY of his shift · rest day (and holiday) work is never late / undertime
        $onShift = $att->filter(fn ($a) => ($a->day_type ?? 'regular') === 'regular' && !($a->worked_minutes > 0 && $bfDay($a)));
        $late = (int) $onShift->sum('late_minutes');
        $under = (int) $onShift->sum('undertime_minutes') + (int) $onShift->sum('overbreak_minutes');
        $ndMinutes = (int) $att->sum('night_diff_minutes');

        // approved paid leave in the cut-off: date → days (0.5 for a half day)
        $paidLeave = [];
        foreach (LeaveRequest::query()->with('leaveType')->where('employee_id', $e->id)->where('status', 'approved')
                     ->where('date_from', '<=', $to)->where('date_to', '>=', $from)->get() as $l) {
            if (!$l->leaveType?->is_paid) continue;
            for ($d = CarbonImmutable::parse($l->date_from); $d->lessThanOrEqualTo(CarbonImmutable::parse($l->date_to)); $d = $d->addDay()) {
                $key = $d->toDateString();
                if ($key < $from || $key > $to) continue;
                if ($shift && $this->attendance->dayType($shift, $key) !== 'regular') continue;
                $paidLeave[$key] = $l->is_half_day ? 0.5 : 1.0;
            }
        }
        $leaveDays = round(array_sum($paidLeave), 2);

        // absences from the calendar: regular work days with no work and no paid leave
        $absentDays = 0.0;
        $workedOn = $worked->keyBy(fn ($a) => $a->work_date->format('Y-m-d'));
        for ($d = CarbonImmutable::parse($from); $d->lessThanOrEqualTo(CarbonImmutable::parse($to)); $d = $d->addDay()) {
            $key = $d->toDateString();
            if ($shift && $this->attendance->dayType($shift, $key) !== 'regular') continue;
            if ($workedOn->has($key)) continue;
            $absentDays += 1 - ($paidLeave[$key] ?? 0);
        }

        // basic = days present × daily rate (monthly-paid too: daily = monthly × 12 ÷ work days a year)
        //   absent days are simply not paid · paid leave and overtime are their own earnings
        $basic = round($daysWorked * $daily, 2);
        $line('earning', 'BASIC', 'Basic pay (days present)', $basic, $daysWorked, $daily);
        $absentDeduction = 0.0;
        $leavePay = round($leaveDays * $daily, 2);
        $line('earning', 'LEAVE', 'Paid leave', $leavePay, $leaveDays, $daily);
        $lateDeduction = round(($late + $under) * $perMinute, 2);
        $line('deduction', 'LATE_UT', 'Late / undertime', $lateDeduction, $late + $under, $perMinute);

        // holiday / rest day premiums on worked days + unworked regular holiday for daily-paid
        $holidayPay = 0.0;
        $premiumCode = ['rest_day' => 'RD', 'special' => 'SH', 'regular_holiday' => 'RH'];
        foreach ($worked as $a) {
            if (!isset($premiumCode[$a->day_type])) continue;
            if ($a->day_type === 'rest_day' && isset($filedWork[$a->work_date->format('Y-m-d')])) continue;   // paid as birthday / fiesta below (double, not stacked)
            $code = $premiumCode[$a->day_type];
            $mult = $rates[$code] ?? 1;
            // rest day: not in Basic pay → hours worked × hourly × RD (1.30) · special / regular holiday: in Basic pay → only the premium (rate − 1)
            $pay = $a->day_type === 'rest_day' ? $mult : $mult - 1;
            $amt = round($a->worked_minutes * $perMinute * $pay, 2);
            $holidayPay += $amt;
            $line('earning', $code, "Premium {$a->work_date->format('M d')} ({$code})", $amt, round($a->worked_minutes / 60, 2), $hourly * $pay);
        }
        {
            // regular holiday not worked: paid (one day), monthly- and daily-paid
            $workedDates = $worked->map(fn ($a) => $a->work_date->format('Y-m-d'))->all();
            foreach (Holiday::query()->where('holiday_type', 'regular')->whereBetween('holiday_date', [$from, $to])->get() as $h) {
                if (in_array($h->holiday_date->format('Y-m-d'), $workedDates, true)) continue;
                $holidayPay += $daily;
                $line('earning', 'RH_UNWORKED', "Regular holiday {$h->holiday_date->format('M d')}", $daily, 1, $daily);
            }
        }
        $fiestas = $filedWork && \Illuminate\Support\Facades\Schema::hasTable('m_fiesta')
            ? DB::table('m_fiesta')->where('is_active', 1)->whereBetween('fiesta_date', [$from, $to])
                ->where(fn ($q) => $q->whereNull('company_caid')->orWhere('company_caid', $e->company_caid))
                ->get(['fiesta_date', 'name'])->keyBy(fn ($f) => CarbonImmutable::parse($f->fiesta_date)->toDateString())
            : collect();
        foreach ($worked as $a) {
            $key = $a->work_date->format('Y-m-d');
            $code = $filedWork[$key] ?? null;
            if (!$code || !in_array($a->day_type, ['regular', 'rest_day'], true)) continue;   // filed · work day or rest day (holiday pays its own)
            // same as a regular holiday: 1 full day + the hours worked × hourly × (rate − 1)
            //   on his REST DAY it is a "regular holiday on a rest day": rate BDAY_RD / FIESTA_RD 2.60 (2.00 × 1.30)
            $rd = $a->day_type === 'rest_day';
            $mult = $rd ? (float) ($rates["{$code}_RD"] ?? ((float) ($rates[$code] ?? 2) * 1.30)) : (float) ($rates[$code] ?? 2);
            $label = ($code === 'BDAY' ? 'Birthday Work' : ('Fiesta Work' . (isset($fiestas[$key]) ? " · {$fiestas[$key]->name}" : ''))) . ($rd ? ' · rest day' : '');
            $when = $a->work_date->format('M d');
            $holidayPay += $daily;
            $line('earning', "{$code}_DAY", "{$label} {$when}", round($daily, 2), 1, $daily);
            $amt = round($a->worked_minutes * $perMinute * ($mult - 1), 2);
            $holidayPay += $amt;
            $line('earning', $code, "{$label} {$when} · premium", $amt, round($a->worked_minutes / 60, 2), $hourly * ($mult - 1));
        }
        $holidayPay = round($holidayPay, 2);

        // overtime (approved)
        $otPay = 0.0;
        $otMinutes = 0;
        $otNd = [];                                                                     // [overtime, night minutes, OT rate, ND rate, tag]
        foreach (Overtime::query()->where('employee_id', $e->id)->where('status', 'approved')->whereBetween('work_date', [$from, $to])->get() as $ot) {
            $code = $ot->pay_rate_code ?: 'REG_OT';
            $mult = $rates[$code] ?? 1.25;
            // OT on a filed + approved Birthday / Fiesta Work day → BDAY_OT / FIESTA_OT (2.60 = 2.00 × 1.30, like regular holiday OT), not the filed OT rate
            $bf = $filedWork[$ot->work_date->format('Y-m-d')] ?? null;
            $tag = '';
            if ($bf) {
                // OT on his rest day too → BDAY_RD_OT / FIESTA_RD_OT 3.38 (2.60 × 1.30) · work day → BDAY_OT / FIESTA_OT 2.60
                $otRd = ($att->first(fn ($x) => $x->work_date->format('Y-m-d') === $ot->work_date->format('Y-m-d'))?->day_type) === 'rest_day';
                $code = $otRd ? "{$bf}_RD_OT" : "{$bf}_OT";
                $base = $otRd ? (float) ($rates["{$bf}_RD"] ?? ((float) ($rates[$bf] ?? 2) * 1.30)) : (float) ($rates[$bf] ?? 2);
                $mult = (float) ($rates[$code] ?? round($base * 1.30, 4));
                $tag = ($bf === 'BDAY' ? ' (Birthday Work' : ' (Fiesta Work') . ($otRd ? ' · rest day)' : ')');
            }
            $amt = round($ot->minutes * $perMinute * $mult, 2);
            $otPay += $amt;
            $otMinutes += (int) $ot->minutes;
            $line('earning', $code, "Overtime {$ot->work_date->format('M d')}{$tag}", $amt, round($ot->minutes / 60, 2), $hourly * $mult, 'overtime', $ot->id);
            // NIGHT DIFF ON OVERTIME: OT minutes inside the night-diff window (10 PM – 6 AM) → + hourly × OT rate × ND rate (10%)
            //   (the shift's own night diff is below; OT time is outside the shift, so it is counted here)
            if ($ot->time_start && $ot->time_end && ($ndSet = NightDiffSetting::inForce($ot->work_date->toDateString()))) {
                $night = $this->attendance->overlapNight(CarbonImmutable::parse($ot->time_start), CarbonImmutable::parse($ot->time_end), $ndSet);
                $night = min($night, (int) $ot->minutes);                               // never more than the approved OT
                if ($night > 0) $otNd[] = [$ot, $night, $mult, (float) $ndSet->rate, $tag];
            }
        }
        $otPay = round($otPay, 2);

        // night differential
        $ndRate = (float) (NightDiffSetting::inForce($to)?->rate ?? 0);
        $ndPay = round($ndMinutes * $perMinute * $ndRate, 2);
        $line('earning', 'ND', 'Night differential', $ndPay, round($ndMinutes / 60, 2), $hourly * $ndRate);
        foreach ($otNd as [$ot, $night, $mult, $rate, $tag]) {
            $amt = round($night * $perMinute * $mult * $rate, 2);
            $ndPay += $amt;
            $ndMinutes += $night;
            $line('earning', 'OT_ND', "Night differential on overtime {$ot->work_date->format('M d')}{$tag}", $amt, round($night / 60, 2), $hourly * $mult * $rate, 'overtime', $ot->id);
        }
        $ndPay = round($ndPay, 2);

        // $allowance = round((float) ($salary?->allowance ?? $e->allowance ?? 0) / $perMonth, 2);
        // $line('earning', 'ALLOW', 'Allowance', $allowance);
        // allowances of the salary rate (meal, fuel …): only the ones for this cut-off (cutoff_id null = every cut-off)
        //   a rate without allowance lines keeps the old "allowance per month" ÷ cut-offs
        $alwRows = ($salary && \Illuminate\Support\Facades\Schema::hasTable('t_employee_salary_allowance'))
            ? DB::table('t_employee_salary_allowance')->where('salary_id', $salary->id)->orderBy('id')->get() : collect();
        if ($alwRows->isNotEmpty()) {
            $allowance = 0.0;
            foreach ($alwRows as $a) {
                if ($a->cutoff_id && (int) $a->cutoff_id !== (int) $run->cutoff_id) continue;   // paid in another cut-off
                $amt = round((float) $a->amount, 2);
                $allowance += $amt;
                $line('earning', 'ALLOW', $a->name, $amt);
            }
            $allowance = round($allowance, 2);
        } else {
            $allowance = round((float) ($salary?->allowance ?? $e->allowance ?? 0) / $perMonth, 2);
            $line('earning', 'ALLOW', 'Allowance', $allowance);
        }

        // PO (HR → PO): ALLOWANCE → added to the pay · UTANG → deducted (below)
        //   every PO dated up to this cut-off that no approved payroll has taken yet · unticked on the payslip → waits for the next payroll
        $poUtang = 0.0;
        $skipRow = \Illuminate\Support\Facades\Schema::hasColumn('t_payroll_exclusion', 'skip_po_ids')
            ? DB::table('t_payroll_exclusion')->where('payroll_run_id', $run->id)->where('employee_id', $e->id)->first() : null;
        $skipPo = array_map('intval', (array) json_decode($skipRow->skip_po_ids ?? '[]', true));
        $skipIns = array_map('intval', (array) json_decode($skipRow->skip_insurance_ids ?? '[]', true));
        foreach ($this->poDues($run, $e->id) as $po) {
            if (in_array($po['id'], $skipPo, true)) continue;
            if ($po['type'] === 'allowance') { $allowance += $po['amount']; $line('earning', 'PO_ALW', "{$po['label']} (allowance)", $po['amount'], null, null, 'employee_po', $po['id']); }
            else { $poUtang += $po['amount']; $line('deduction', 'PO_UTANG', "{$po['label']} (utang)", $po['amount'], null, null, 'employee_po', $po['id']); }
        }
        $allowance = round($allowance, 2);
        $poUtang = round($poUtang, 2);

        $gross = round($basic + $leavePay + $holidayPay + $otPay + $ndPay + $allowance - $absentDeduction - $lateDeduction, 2);

        // contributions: SSS / PhilHealth bracket of this cut-off's GROSS PAY (Pag-IBIG: monthly rate)
        //   × the share this cut-off deducts (0 none · 0.5 half · 1 whole)
        $c = $this->contributions($monthly, $to, $gross);
        // skipped for this employee in this payroll (set before approval)
        $skip = PayrollExclusion::query()->where('payroll_run_id', $run->id)->where('employee_id', $e->id)->first();
        $skipped = ['SSS' => (bool) $skip?->skip_sss, 'PHILHEALTH' => (bool) $skip?->skip_philhealth, 'PAGIBIG' => (bool) $skip?->skip_pagibig];
        // bracket chosen on the payslip for this employee in this payroll (instead of the bracket of the gross)
        if (!empty($skip?->sss_bracket_id) && ($b = SssBracket::find($skip->sss_bracket_id))) {
            $c['SSS'] = ['ee' => (float) $b->ee, 'er' => (float) $b->er, 'ec' => (float) $b->ec, 'base' => (float) $b->mo_sal_credit, 'bracket' => $b->bracket_code];
        }
        if (!empty($skip?->phic_bracket_id) && ($b = PhicBracket::find($skip->phic_bracket_id))) {
            $c['PHILHEALTH'] = ['ee' => (float) $b->ps, 'er' => (float) $b->es, 'ec' => 0.0, 'base' => (float) $b->mo_sal_credit, 'bracket' => $b->bracket_code];
        }
        if ($skip && $skip->pagibig_ee !== null && isset($skip->pagibig_ee)) {
            $c['PAGIBIG']['ee'] = (float) $skip->pagibig_ee;
        }
        $part = function (string $type) use ($c, $run, $skipped) {
            $share = $skipped[$type] ? 0.0 : $run->shareOf($type);
            return array_map(fn ($v) => round((float) $v * $share, 2), ['ee' => $c[$type]['ee'], 'er' => $c[$type]['er'], 'ec' => $c[$type]['ec']]);
        };
        $sss = $part('SSS');
        $phic = $part('PHILHEALTH');
        $hdmf = $part('PAGIBIG');
        // exempt on the salary rate: the COMPANY pays the employee share → not deducted from the employee, added to the employer share
        $exempt = ['SSS' => (bool) ($salary?->exempt_sss ?? false), 'PHILHEALTH' => (bool) ($salary?->exempt_philhealth ?? false), 'PAGIBIG' => (bool) ($salary?->exempt_pagibig ?? false)];
        $coPaid = ['SSS' => 0.0, 'PHILHEALTH' => 0.0, 'PAGIBIG' => 0.0];
        // ($ctype, not $type: $type is the salary type saved on the item)
        foreach (['SSS' => 'sss', 'PHILHEALTH' => 'phic', 'PAGIBIG' => 'hdmf'] as $ctype => $var) {
            if (!$exempt[$ctype] || ${$var}['ee'] <= 0) continue;
            $coPaid[$ctype] = ${$var}['ee'];
            ${$var}['ee'] = 0.0;
        }
        $label = function (string $name, string $type) use ($c, $run, $skipped) {
            $share = $skipped[$type] ? 0.0 : $run->shareOf($type);
            $code = $c[$type]['bracket'] ?? null;
            return trim($name . ($code ? " · {$code}" : '') . ($share > 0 && $share < 1 ? ' (half)' : ''));
        };
        $line('deduction', 'SSS', $label('SSS', 'SSS'), $sss['ee']);
        $line('deduction', 'PHIC', $label('PhilHealth', 'PHILHEALTH'), $phic['ee']);
        $line('deduction', 'HDMF', 'Pag-IBIG', $hdmf['ee']);
        $line('employer', 'SSS_ER', 'SSS (employer)', $sss['er'] + $sss['ec']);
        $line('employer', 'PHIC_ER', 'PhilHealth (employer)', $phic['er']);
        $line('employer', 'HDMF_ER', 'Pag-IBIG (employer)', $hdmf['er']);
        $line('employer', 'SSS_CO', 'SSS · employee share paid by the company', $coPaid['SSS']);
        $line('employer', 'PHIC_CO', 'PhilHealth · employee share paid by the company', $coPaid['PHILHEALTH']);
        $line('employer', 'HDMF_CO', 'Pag-IBIG · employee share paid by the company', $coPaid['PAGIBIG']);
        $eeContrib = $sss['ee'] + $phic['ee'] + $hdmf['ee'];

        // tax
        $taxable = round(max(0, $gross - $allowance - $eeContrib), 2);
        // unticked on the payslip ("Deduct in this payroll · this employee only") → no withholding tax in this payroll
        $tax = !empty($skip?->skip_tax) ? 0.0 : $this->withholdingTax($taxable, $run->frequency, $to);
        $line('deduction', 'WTAX', 'Withholding tax', $tax);

        // loans (never more than what is left)
        $loanTotal = 0.0;
        if ($run->deduct_loans && !$skip?->skip_loans) {
            $left = max(0, $gross - $eeContrib - $tax);
            $skipLoans = array_map('intval', (array) ($skip?->skip_loan_ids ?? []));
            foreach ($this->lending->payrollDues($e->id, $to, $run->pay_date) as $due) { // dues up to the pay date's half-month
                if (in_array((int) $due['loan']->id, $skipLoans, true)) continue; // this loan is not deducted this cut-off
                $amt = round(min($due['amount'], $left), 2);
                if ($amt <= 0) break;
                $left -= $amt;
                $loanTotal += $amt;
                $line('deduction', 'LOAN', "Loan {$due['loan']->reference_no}", $amt, null, null, 'lending_loan', $due['loan']->id);
            }
        }
        $loanTotal = round($loanTotal, 2);

        // INSURANCE (HR → Insurance): the month's amount while start month ≤ this month ≤ start + term − 1,
        //   at its cut-off (none = every cut-off, split) · dividend half → employee half deducted, company half as employer share
        //   unticked on the payslip → not deducted in this payroll
        $insEe = 0.0;
        foreach ($this->insuranceDues($run, $e->id) as $ins) {
            if (in_array($ins['id'], $skipIns, true)) continue;
            $insEe += $ins['ee'];
            $line('deduction', 'INSURANCE', $ins['label'], $ins['ee'], null, null, 'employee_insurance', $ins['id']);
            if ($ins['co'] > 0) $line('employer', 'INSURANCE_CO', "{$ins['description']} (company half)", $ins['co'], null, null, 'employee_insurance', $ins['id']);
        }
        $insEe = round($insEe, 2);

        $deductions = round($eeContrib + $tax + $loanTotal + $poUtang + $insEe, 2);
        $bank = EmployeeBank::query()->where('employee_id', $e->id)->where('is_active', true)->orderByDesc('is_default')->first();

        $item = PayrollItem::query()->firstOrNew(['payroll_run_id' => $run->id, 'employee_id' => $e->id]);
        $item->fill([
            'payroll_run_id' => $run->id, 'employee_id' => $e->id, 'employee_salary_id' => $salary?->id,
            'salary_type' => $type, 'daily_rate' => $daily, 'monthly_rate' => $monthly, 'hourly_rate' => $hourly,
            'days_worked' => $daysWorked, 'days_absent' => $absentDays, 'days_paid_leave' => $leaveDays,
            'late_minutes' => $late, 'undertime_minutes' => $under, 'ot_minutes' => $otMinutes, 'night_diff_minutes' => $ndMinutes,
            'basic_pay' => $basic, 'ot_pay' => $otPay, 'night_diff_pay' => $ndPay, 'holiday_pay' => $holidayPay, 'leave_pay' => $leavePay,
            'allowance' => $allowance, 'gross_pay' => $gross,
            'late_undertime_deduction' => $lateDeduction, 'absent_deduction' => $absentDeduction,
            // 'sss_ee' => $sss['ee'], 'sss_er' => $sss['er'], 'sss_ec' => $sss['ec'],
            // 'philhealth_ee' => $phic['ee'], 'philhealth_er' => $phic['er'], 'pagibig_ee' => $hdmf['ee'], 'pagibig_er' => $hdmf['er'],
            // company-paid employee share is part of the employer share
            'sss_ee' => $sss['ee'], 'sss_er' => round($sss['er'] + $coPaid['SSS'], 2), 'sss_ec' => $sss['ec'],
            'philhealth_ee' => $phic['ee'], 'philhealth_er' => round($phic['er'] + $coPaid['PHILHEALTH'], 2),
            'pagibig_ee' => $hdmf['ee'], 'pagibig_er' => round($hdmf['er'] + $coPaid['PAGIBIG'], 2),
            'taxable_income' => $taxable, 'withholding_tax' => $tax, 'loan_deduction' => $loanTotal,
            'total_deductions' => $deductions, 'net_pay' => round($gross - $deductions, 2),
            'employee_bank_id' => $bank?->id, 'bank_name' => $bank?->bank_name, 'account_no' => $bank?->account_no ?? $e->mccb_acc,
            'status' => 'draft',
        ])->save();
        PayrollItemLine::query()->where('payroll_item_id', $item->id)->delete();
        foreach ($lines as $l) {
            PayrollItemLine::create([
                'payroll_item_id' => $item->id, 'kind' => $l['kind'], 'code' => $l['code'], 'description' => $l['description'],
                'quantity' => $l['qty'], 'rate' => $l['rate'], 'amount' => round($l['amount'], 2),
                'reference_type' => $l['refType'], 'reference_id' => $l['refId'],
            ]);
        }
        return $item;
    }

    /** approve: post the loan deductions as payments, lock attendance / OT to this run */
    /** PO of this employee for this payroll: dated up to the cut-off end, not taken by another approved payroll yet. */
    public function poDues(PayrollRun $run, int $employeeId): array
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('t_employee_po')) return [];
        $to = CarbonImmutable::parse($run->period_to, self::TZ)->toDateString();
        $taken = DB::table('t_payroll_item_line as L')
            ->join('t_payroll_item as I', 'I.id', '=', 'L.payroll_item_id')
            ->join('t_payroll_run as R', 'R.id', '=', 'I.payroll_run_id')
            ->where('L.reference_type', 'employee_po')->where('I.employee_id', $employeeId)
            ->where('R.id', '<>', $run->id)->whereIn('R.status', ['approved', 'released'])
            ->pluck('L.reference_id')->map(fn ($v) => (int) $v)->all();
        $out = [];
        foreach (DB::table('t_employee_po')->where('employee_id', $employeeId)->where('po_date', '<=', $to)->orderBy('po_date')->orderBy('id')->get() as $po) {
            if (in_array((int) $po->id, $taken, true)) continue;
            $out[] = ['id' => (int) $po->id, 'type' => $po->type, 'amount' => round((float) $po->amount, 2), 'date' => $po->po_date,
                'label' => 'PO ' . CarbonImmutable::parse($po->po_date)->format('M d') . ($po->remarks ? " · {$po->remarks}" : '')];
        }
        return $out;
    }

    /** One month of an insurance: AMOUNT is the whole-term total → a month = amount ÷ term (the last month takes the centavo rest)
     *  · dividend half → the employee pays half of the month, the company the other half.  $k = 0 for the first month. */
    public static function insuranceMonth(object $ins, int $k): array
    {
        $term = max(1, (int) $ins->term_months);
        $eeAll = $ins->dividend === 'half' ? round((float) $ins->amount / 2, 2) : round((float) $ins->amount, 2);
        $coAll = round((float) $ins->amount - $eeAll, 2);
        $part = fn (float $all) => $k >= $term - 1 ? round($all - round($all / $term, 2) * ($term - 1), 2) : round($all / $term, 2);
        $ee = $part($eeAll);
        $co = $part($coAll);
        return ['total' => round($ee + $co, 2), 'ee' => $ee, 'co' => $co];
    }

    /** Insurance of this employee due in this payroll (its month, its cut-off), less what the month already has paid
     *  (manual payments in HR → Insurance + approved payrolls) · a month paid in full is not deducted again. */
    public function insuranceDues(PayrollRun $run, int $employeeId): array
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('t_employee_insurance')) return [];
        $to = CarbonImmutable::parse($run->period_to, self::TZ)->toDateString();
        $perMonth = $run->frequency === 'semi_monthly' ? 2 : ($run->frequency === 'weekly' ? 52 / 12 : 1);
        $month = CarbonImmutable::parse($to)->startOfMonth();
        $out = [];
        foreach (DB::table('t_employee_insurance')->where('employee_id', $employeeId)->where('is_active', 1)->orderBy('id')->get() as $ins) {
            $start = CarbonImmutable::parse($ins->start_date)->startOfMonth();
            $end = $start->addMonths(max(1, (int) $ins->term_months) - 1);
            if ($month->lessThan($start) || $month->greaterThan($end)) continue;
            if ($ins->cutoff_id && (int) $ins->cutoff_id !== (int) $run->cutoff_id) continue;      // deducted in another cut-off
            $half = $ins->dividend === 'half';
            $monthEe = self::insuranceMonth($ins, $start->diffInMonths($month))['ee'];
            $paid = $this->insurancePaid((int) $ins->id, $month->format('Y-m'), $run->id);
            $left = round($monthEe - $paid['manual'] - $paid['payroll'], 2);
            if ($left <= 0) continue;                                                              // this month is already paid
            $ee = min(round($monthEe / ($ins->cutoff_id ? 1 : $perMonth), 2), $left);
            $n = $start->diffInMonths($month) + 1;
            $out[] = ['id' => (int) $ins->id, 'description' => $ins->description, 'ee' => $ee, 'co' => $half ? $ee : 0.0, 'month' => $month->format('Y-m'),
                'label' => "{$ins->description} ({$n}/{$ins->term_months})" . ($half ? ' · half' : '')];
        }
        return $out;
    }

    /** employee share paid for one insurance month: manual (HR → Insurance) and approved payrolls (other than $exceptRun) */
    public function insurancePaid(int $insuranceId, string $ym, ?int $exceptRun = null): array
    {
        $from = CarbonImmutable::parse("{$ym}-01")->toDateString();
        $to = CarbonImmutable::parse("{$ym}-01")->endOfMonth()->toDateString();
        $manual = \Illuminate\Support\Facades\Schema::hasTable('t_employee_insurance_payment')
            ? (float) DB::table('t_employee_insurance_payment')->where('insurance_id', $insuranceId)->where('month', $from)->sum('amount') : 0.0;
        $payroll = (float) DB::table('t_payroll_item_line as L')
            ->join('t_payroll_item as I', 'I.id', '=', 'L.payroll_item_id')
            ->join('t_payroll_run as R', 'R.id', '=', 'I.payroll_run_id')
            ->where('L.reference_type', 'employee_insurance')->where('L.reference_id', $insuranceId)->where('L.code', 'INSURANCE')
            ->whereIn('R.status', ['approved', 'released'])->whereBetween('R.period_to', [$from, $to])
            ->when($exceptRun, fn ($q) => $q->where('R.id', '<>', $exceptRun))
            ->sum('L.amount');
        return ['manual' => round($manual, 2), 'payroll' => round($payroll, 2)];
    }

    public function approve(PayrollRun $run, ?int $by = null): PayrollRun
    {
        if ($run->status !== 'computed') throw new RuntimeException('Compute the payroll first.');
        DB::transaction(function () use ($run, $by) {
            foreach ($run->items()->with('lines')->get() as $item) {
                foreach ($item->lines->where('reference_type', 'lending_loan') as $l) {
                    $this->lending->pay(LendingLoan::findOrFail($l->reference_id), (float) $l->amount, $run->pay_date, 'payroll', $item->id, $by, null, "Payroll {$run->code}");
                }
                $item->update(['status' => 'final']);
            }
            Attendance::query()->whereBetween('work_date', [$run->period_from, $run->period_to])->whereIn('employee_id', $run->items()->pluck('employee_id'))
                ->update(['payroll_run_id' => $run->id]);
            Overtime::query()->where('status', 'approved')->whereBetween('work_date', [$run->period_from, $run->period_to])
                ->whereIn('employee_id', $run->items()->pluck('employee_id'))->update(['payroll_run_id' => $run->id]);
            $run->update(['status' => 'approved', 'approved_by' => $by, 'approved_at' => now(self::TZ)]);
        });
        return $run->fresh();
    }

    /** undo approval: remove the loan payments it posted, unlock attendance / OT, back to computed */
    public function undoApprove(PayrollRun $run): PayrollRun
    {
        if ($run->status === 'released') throw new RuntimeException('Undo the release first.');
        if ($run->status !== 'approved') throw new RuntimeException('Only an approved payroll can be undone.');
        DB::transaction(function () use ($run) {
            $itemIds = $run->items()->pluck('id')->all();
            $this->lending->reversePayrollPayments($itemIds);
            Attendance::query()->where('payroll_run_id', $run->id)->update(['payroll_run_id' => null]);
            Overtime::query()->where('payroll_run_id', $run->id)->update(['payroll_run_id' => null]);
            PayrollItem::query()->whereIn('id', $itemIds ?: [0])->update(['status' => 'draft']);
            $run->update(['status' => 'computed', 'approved_by' => null, 'approved_at' => null]);
        });
        return $run->fresh();
    }
}