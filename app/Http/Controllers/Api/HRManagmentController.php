<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\BiometricLog;
use App\Models\BiometricMap;
use App\Models\ClientAccount;
use App\Models\ContributionSetting;
use App\Models\Employee;
use App\Models\EmployeeBank;
use App\Models\EmployeeLeaveCredit;
use App\Models\EmployeeSalary;
use App\Models\EmployeeShiftLog;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\LendingInvestment;
use App\Models\LendingLoan;
use App\Models\LendingMember;
use App\Models\LendingSetting;
use App\Models\NightDiffSetting;
use App\Models\Overtime;
use App\Models\PayRate;
use App\Models\PayrollCutoff;
use App\Models\PhicBracket;
use App\Models\SssBracket;
use App\Models\PayrollExclusion;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Shift;
use App\Models\WithholdingTax;
use App\Services\AttendanceCalculator;
use App\Services\BiometricImporter;
use App\Services\LendingCalculator;
use App\Services\PayrollCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;
use App\Http\Controllers\Concerns\IdentifiesStaff;

/**
 * HR Management + Lending — every date / time is Philippine time (Asia/Manila).
 * Routes: routes/api_hr.php
 */
class HRManagmentController extends Controller
{
    use IdentifiesStaff; // me(), loginName(), photoUrl(), employeeRules() — shared with ProfileController

    const TZ = 'Asia/Manila';

    /** monthly rate = daily rate × 20 days */
    const DAYS_PER_MONTH = 20;

    public function __construct(
        private AttendanceCalculator $attendanceCalc,
        private PayrollCalculator $payrollCalc,
        private LendingCalculator $lending,
    ) {
    }

    /** m_user_type ids that can approve payroll by override: 2 = CEO, 4 = SUPERVISOR */
    const SUPERVISOR_TYPES = [2, 4];

    /**
     * supervisor override: ALWAYS a supervisor's username + password (m_user_staff, hashed)
     * returns [approver employee_id or null, 'override', approver login]
     */
    private function supervisorApproval(Request $request): array
    {
        $d = $request->validate(['username' => ['required', 'string'], 'password' => ['required', 'string']],
            ['username.required' => 'Supervisor username is required', 'password.required' => 'Supervisor password is required']);
        $q = DB::table('m_user_staff')->where('username', $d['username']);
        if (Schema::hasColumn('m_user_staff', 'is_active')) $q->where('is_active', 1);
        $u = $q->first();
        if (!$u || !Hash::check((string) $d['password'], (string) $u->password)) abort(422, 'Wrong supervisor username or password.');
        if (!in_array((int) ($u->user_type_id ?? 0), self::SUPERVISOR_TYPES, true)) abort(422, "{$u->username} is not a supervisor.");
        $empId = (int) ($u->employee_id ?? 0);
        return [$empId ?: null, 'override', $u];
    }

    /* POST /hr/payroll/{id}/exclusions   { employee_id, skip_sss, skip_philhealth, skip_pagibig, skip_loans, remarks }  before approval → recomputes that employee */
    public function savePayrollExclusion(Request $request, int $id)
    {
        $d = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:m_employee,id'],
            'skip_sss' => ['boolean'], 'skip_philhealth' => ['boolean'], 'skip_pagibig' => ['boolean'], 'skip_loans' => ['boolean'],
            'skip_tax' => ['boolean'],                                                    // withholding tax not deducted for this employee in this payroll
            // bracket chosen on the payslip (null = automatic by the gross)
            'sss_bracket_id' => ['nullable', 'integer'], 'phic_bracket_id' => ['nullable', 'integer'], 'pagibig_ee' => ['nullable', 'numeric', 'min:0'],
            'skip_loan_ids' => ['nullable', 'array'], 'skip_loan_ids.*' => ['integer'],
            // PO / insurance records not deducted in this payroll (PO waits for the next payroll)
            'skip_po_ids' => ['nullable', 'array'], 'skip_po_ids.*' => ['integer'],
            'skip_insurance_ids' => ['nullable', 'array'], 'skip_insurance_ids.*' => ['integer'],
            'remarks' => ['nullable', 'string', 'max:255'],
        ]);
        $run = PayrollRun::findOrFail($id);
        if (!in_array($run->status, ['draft', 'computed'], true)) abort(422, 'The payroll is already approved. Undo the approval first.');
        $flags = array_map(fn ($k) => (bool) ($d[$k] ?? false), ['skip_sss' => 'skip_sss', 'skip_philhealth' => 'skip_philhealth', 'skip_pagibig' => 'skip_pagibig', 'skip_loans' => 'skip_loans']);
        $skipTax = (bool) ($d['skip_tax'] ?? false);
        $pick = ['sss_bracket_id' => $d['sss_bracket_id'] ?? null, 'phic_bracket_id' => $d['phic_bracket_id'] ?? null,
            'pagibig_ee' => isset($d['pagibig_ee']) && $d['pagibig_ee'] !== '' ? round((float) $d['pagibig_ee'], 2) : null];
        $hasPick = count(array_filter($pick, fn ($v) => $v !== null)) > 0;
        $loanIds = array_values(array_unique(array_map('intval', $d['skip_loan_ids'] ?? [])));
        $poIds = array_values(array_unique(array_map('intval', $d['skip_po_ids'] ?? [])));
        $insIds = array_values(array_unique(array_map('intval', $d['skip_insurance_ids'] ?? [])));
        if (in_array(true, $flags, true) || $loanIds || $skipTax || $hasPick || $poIds || $insIds) {
            PayrollExclusion::updateOrCreate(['payroll_run_id' => $run->id, 'employee_id' => $d['employee_id']], $flags + [
                'skip_loan_ids' => $loanIds ?: null, 'remarks' => $d['remarks'] ?? null, 'created_by' => $this->me($request),
            ]);
            // skip_tax saved directly (the model's fillable list doesn't have to change)
            if (\Illuminate\Support\Facades\Schema::hasColumn('t_payroll_exclusion', 'skip_tax')) {
                DB::table('t_payroll_exclusion')->where('payroll_run_id', $run->id)->where('employee_id', $d['employee_id'])->update(['skip_tax' => $skipTax]);
            }
            if (\Illuminate\Support\Facades\Schema::hasColumn('t_payroll_exclusion', 'sss_bracket_id')) {
                DB::table('t_payroll_exclusion')->where('payroll_run_id', $run->id)->where('employee_id', $d['employee_id'])->update($pick);
            }
            if (\Illuminate\Support\Facades\Schema::hasColumn('t_payroll_exclusion', 'skip_po_ids')) {
                DB::table('t_payroll_exclusion')->where('payroll_run_id', $run->id)->where('employee_id', $d['employee_id'])->update([
                    'skip_po_ids' => $poIds ? json_encode($poIds) : null, 'skip_insurance_ids' => $insIds ? json_encode($insIds) : null,
                ]);
            }
        } else {
            PayrollExclusion::query()->where('payroll_run_id', $run->id)->where('employee_id', $d['employee_id'])->delete();
        }
        if ($run->status === 'computed') $this->attempt(fn () => $this->payrollCalc->compute($run, [$d['employee_id']]));
        return response()->json(['message' => 'Deductions of this employee updated.']);
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TZ);
    }

    /** run a calculator call and turn its RuntimeException into a 422 */
    private function attempt(callable $fn)
    {
        try {
            return $fn();
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }
    }

    /* =====================================================================
       SETTINGS
       ===================================================================== */

    /* GET /hr/lookups */
    public function lookups()
    {
        return response()->json([
            'shifts'        => Shift::query()->orderByDesc('is_default')->orderBy('name')->get(),
            'leave_types'   => LeaveType::query()->orderBy('name')->get(),
            'pay_rates'     => PayRate::query()->orderBy('code')->get(),
            'night_diff'    => NightDiffSetting::query()->orderByDesc('effective_from')->get(),
            'contributions' => ContributionSetting::query()->orderBy('type')->orderByDesc('effective_from')->get(),
            'lending'       => LendingSetting::query()->orderBy('applies_to')->orderBy('name')->get(),
            'today'         => $this->now()->toDateString(),
        ]);
    }

    /* POST /hr/shifts   PUT /hr/shifts/{id} */
    public function saveShift(Request $request, ?int $id = null)
    {
        $d = $request->validate([
            'code' => ['nullable', 'string', 'max:20'], 'name' => ['required', 'string', 'max:100'],
            'time_in' => ['required', 'date_format:H:i'], 'break_in' => ['nullable', 'date_format:H:i'],
            'break_out' => ['nullable', 'date_format:H:i', 'required_with:break_in'], 'time_out' => ['required', 'date_format:H:i'],
            'is_overnight' => ['boolean'], 'grace_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'work_days' => ['nullable', 'array'], 'work_days.*' => ['integer', 'between:1,7'],
            'paid_hours' => ['nullable', 'numeric', 'min:1', 'max:24'], 'is_default' => ['boolean'], 'is_active' => ['boolean'],
        ]);
        $d['work_days'] = implode(',', $d['work_days'] ?? [1, 2, 3, 4, 5]);
        $d['is_overnight'] = (bool) ($d['is_overnight'] ?? $d['time_out'] <= $d['time_in']);

        $shift = DB::transaction(function () use ($d, $id, $request) {
            if (!empty($d['is_default'])) Shift::query()->where('is_default', true)->update(['is_default' => false]);
            return $id ? tap(Shift::findOrFail($id))->update($d) : Shift::create($d + ['created_by' => $this->me($request)]);
        });
        return response()->json(['message' => 'Shift saved.', 'shift' => $shift]);
    }

    /* PUT /hr/shifts/{id}/default   the shift used for employees without one */
    public function setDefaultShift(int $id)
    {
        DB::transaction(function () use ($id) {
            Shift::query()->update(['is_default' => false]);
            Shift::findOrFail($id)->update(['is_default' => true, 'is_active' => true]);
        });
        return response()->json(['message' => 'Default shift updated.']);
    }

    /* POST /hr/night-diff   a new night-diff setting from a date (old ones stay as history) */
    public function saveNightDiff(Request $request)
    {
        $d = $request->validate([
            'start_time' => ['required', 'date_format:H:i'], 'end_time' => ['required', 'date_format:H:i'],
            'rate' => ['required', 'numeric', 'min:0', 'max:1'], 'effective_from' => ['required', 'date'],
        ]);
        $row = NightDiffSetting::create($d + ['is_active' => true, 'created_by' => $this->me($request)]);
        return response()->json(['message' => 'Night differential saved.', 'setting' => $row]);
    }

    /* PUT /hr/pay-rates/{id} */
    public function savePayRate(Request $request, int $id)
    {
        $d = $request->validate(['description' => ['required', 'string', 'max:150'], 'multiplier' => ['required', 'numeric', 'min:0', 'max:10'], 'is_active' => ['boolean']]);
        PayRate::findOrFail($id)->update($d);
        return response()->json(['message' => 'Pay rate saved.']);
    }

    /* GET /hr/holidays?year=   POST /hr/holidays   DELETE /hr/holidays/{id} */
    public function holidays(Request $request)
    {
        $year = (int) ($request->query('year') ?: $this->now()->year);
        return response()->json(Holiday::query()->whereYear('holiday_date', $year)->orderBy('holiday_date')->get());
    }

    public function saveHoliday(Request $request)
    {
        $d = $request->validate([
            'holiday_date' => ['required', 'date'], 'name' => ['required', 'string', 'max:150'],
            'holiday_type' => ['required', 'in:regular,special,special_working'],
        ]);
        $row = Holiday::updateOrCreate(['holiday_date' => $d['holiday_date']], $d);
        return response()->json(['message' => 'Holiday saved.', 'holiday' => $row]);
    }

    public function deleteHoliday(int $id)
    {
        Holiday::findOrFail($id)->delete();
        return response()->json(['message' => 'Holiday removed.']);
    }

    /* POST /hr/leave-types   PUT /hr/leave-types/{id} */
    public function saveLeaveType(Request $request, ?int $id = null)
    {
        $d = $request->validate([
            'code' => ['required', 'string', 'max:10', Rule::unique('m_leave_type', 'code')->ignore($id)],
            'name' => ['required', 'string', 'max:100'], 'is_paid' => ['boolean'], 'default_days' => ['required', 'numeric', 'min:0', 'max:366'],
            'is_convertible' => ['boolean'], 'requires_attachment' => ['boolean'], 'is_active' => ['boolean'],
        ]);
        $row = $id ? tap(LeaveType::findOrFail($id))->update($d) : LeaveType::create($d);
        return response()->json(['message' => 'Leave type saved.', 'leave_type' => $row]);
    }

    /* POST /hr/contribution-settings   a new rate from a date (old ones stay as history) */
    public function saveContribution(Request $request)
    {
        $d = $request->validate([
            'type' => ['required', 'in:SSS,PHILHEALTH,PAGIBIG'], 'effective_from' => ['required', 'date'],
            'ee_rate' => ['required', 'numeric', 'min:0', 'max:1'], 'er_rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'salary_floor' => ['nullable', 'numeric', 'min:0'], 'salary_ceiling' => ['nullable', 'numeric', 'min:0'],
            'bracket_step' => ['nullable', 'numeric', 'min:0'], 'low_salary_limit' => ['nullable', 'numeric', 'min:0'],
            'low_ee_rate' => ['nullable', 'numeric', 'min:0', 'max:1'], 'ec_threshold' => ['nullable', 'numeric', 'min:0'],
            'ec_low' => ['nullable', 'numeric', 'min:0'], 'ec_high' => ['nullable', 'numeric', 'min:0'], 'remarks' => ['nullable', 'string', 'max:255'],
        ]);
        $row = ContributionSetting::updateOrCreate(['type' => $d['type'], 'effective_from' => $d['effective_from']], $d + ['is_active' => true]);
        return response()->json(['message' => 'Contribution rate saved.', 'setting' => $row]);
    }

    /* GET /hr/contribution-preview?monthly=25000   what SSS / PhilHealth / Pag-IBIG would be */
    public function contributionPreview(Request $request)
    {
        $d = $request->validate(['monthly' => ['required', 'numeric', 'min:0'], 'date' => ['nullable', 'date']]);
        return response()->json($this->payrollCalc->contributions((float) $d['monthly'], $d['date'] ?? $this->now()->toDateString()));
    }

    /* GET /hr/withholding-tax?frequency=semi_monthly */
    public function withholdingTax(Request $request)
    {
        $f = $request->query('frequency', 'semi_monthly');
        return response()->json(WithholdingTax::query()->where('frequency', $f)->orderByDesc('effective_from')->orderBy('compensation_from')->get());
    }

    /* =====================================================================
       EMPLOYEE: shift, salary history, bank, leave credits
       ===================================================================== */

    /* GET /hr/employees?status=active|inactive|all   employees for the list and pickers (shift, default rate, company) */
    /* ---------- Branch employees (FEMS → Admin → Employees): one branch only ----------
       Client / client staff logins: ALWAYS their own branch (m_user_client.caid / m_user_client_staff.caid).
       Staff: the branch picked at the top (token caid) when the page asks for it (?branch=current / branch: "current").
       null = no limit (Staff in HR Management). */
    private function branchScope(Request $request, bool $asked = false): ?int
    {
        $u = $request->user();
        $isStaff = $u instanceof \App\Models\UserStaff;
        if ($isStaff && !$asked) return null;
        if (!$isStaff) {
            $c = (int) ($u->caid ?? 0);
            abort_if($c <= 0, 403, 'Your login is not linked to a branch.');
            return $c;
        }
        $tok = method_exists($u, 'currentAccessToken') ? $u->currentAccessToken() : null;
        $c = (int) collect($tok->abilities ?? [])->map(fn ($a) => str_starts_with((string) $a, 'caid:') ? (int) substr((string) $a, 5) : 0)->filter()->first();
        abort_if($c <= 0, 422, 'Pick a branch at the top first.');
        return $c;
    }

    /** a client / client staff login may only touch employees of its own branch */
    private function guardEmployee(Request $request, int $empId): void
    {
        $scope = $this->branchScope($request);
        if ($scope === null) return;
        abort_unless((int) Employee::query()->whereKey($empId)->value('company_caid') === $scope, 404, 'Employee not found.');
    }

    public function employees(Request $request)
    {
        $status = $request->query('status', 'active');
        $scope = $this->branchScope($request, $request->query('branch') === 'current');
        $shifts = Shift::query()->pluck('name', 'id');
        $default = Shift::default();
        $rows = Employee::query()
            ->when($status === 'active', fn ($q) => $q->where('is_active', 1))
            ->when($status === 'inactive', fn ($q) => $q->where(fn ($w) => $w->where('is_active', 0)->orWhereNull('is_active')))
            ->when($scope, fn ($q) => $q->where('company_caid', $scope))
            ->orderBy('last_name')->orderBy('first_name')
            ->get(['id', 'last_name', 'first_name', 'middle_name', 'suffix', 'designation_id', 'shift_id', 'salary_month', 'salary_day', 'company_caid', 'is_active', 'birthdate']);

        // user type = m_user_type of designation_id
        $typeTable = $this->lookupTable('designations');
        $types = collect($this->lookupRows('designations'))->pluck('label', 'value');

        // company = the client account in company_caid
        $companies = ClientAccount::query()->whereIn('id', $rows->pluck('company_caid')->filter()->unique()->values()->all() ?: [0])
            ->get(['id', 'branch_code', 'trade_name'])
            ->mapWithKeys(fn ($a) => [$a->id => trim((string) $a->trade_name) ?: trim((string) $a->branch_code)]);

        return response()->json($rows->map(fn ($e) => [
            'id' => $e->id, 'name' => $e->full_name, 'designation_id' => $e->designation_id, 'is_active' => (bool) $e->is_active,
            'company_caid' => $e->company_caid, 'company' => $companies[$e->company_caid] ?? '',
            'shift_id' => $e->shift_id, 'shift' => $e->shift_id ? ($shifts[$e->shift_id] ?? '') : ($default?->name ?? ''),
            'shift_is_default' => !$e->shift_id, 'salary_month' => (float) $e->salary_month, 'salary_day' => (float) $e->salary_day,
            'user_type' => $e->designation_id ? ($types[(int) $e->designation_id] ?? '') : '',
            'birthdate' => $e->birthdate ? substr((string) $e->birthdate, 0, 10) : null,
        ]));
    }

    /* GET /hr/employees/{id}   everything HR about one employee */
    public function employee(Request $request, int $id)
    {
        $this->guardEmployee($request, $id);
        $e = Employee::findOrFail($id);
        $year = (int) ($request->query('year') ?: $this->now()->year);
        $shift = $this->attendanceCalc->shiftOf($e);
        return response()->json([
            'employee'      => $e->only(['id', 'last_name', 'first_name', 'middle_name', 'suffix', 'sss_no', 'phic_no', 'hdmf_no', 'tin', 'shift_id', 'salary_month', 'salary_day']) + ['full_name' => $e->full_name],
            'profile'       => array_intersect_key($e->toArray(), array_flip(array_merge(['id'], array_keys($this->employeeRules())))),
            'photo_url'     => $this->photoUrl($e->photo_path ?? null),
            'shift'         => $shift,
            'shift_is_default' => !$e->shift_id,
            'shift_history' => EmployeeShiftLog::query()->with('shift:id,code,name')->where('employee_id', $id)->orderByDesc('effective_from')->orderByDesc('id')->get(),
            // 'salaries'      => EmployeeSalary::query()->where('employee_id', $id)->orderByDesc('effective_from')->orderByDesc('id')->get(),
            'salaries'      => $this->salariesWithAllowances($id),
            'banks'         => EmployeeBank::query()->where('employee_id', $id)->orderByDesc('is_default')->get(),
            'leave_credits' => EmployeeLeaveCredit::query()->with('leaveType:id,code,name')->where('employee_id', $id)->where('year', $year)->get(),
        ]);
    }

    /** salary history of an employee, each rate with its allowances */
    private function salariesWithAllowances(int $empId)
    {
        $rows = EmployeeSalary::query()->where('employee_id', $empId)->orderByDesc('effective_from')->orderByDesc('id')->get();
        $alw = Schema::hasTable(self::SALARY_ALLOWANCES)
            ? DB::table(self::SALARY_ALLOWANCES . ' as A')->leftJoin('m_payroll_cutoff as C', 'C.id', '=', 'A.cutoff_id')
                ->whereIn('A.salary_id', $rows->pluck('id')->all() ?: [0])->orderBy('A.id')
                ->get(['A.id', 'A.salary_id', 'A.name', 'A.amount', 'A.cutoff_id', 'C.code as cutoff_code'])->groupBy('salary_id')
            : collect();
        return $rows->map(fn ($r) => $r->toArray() + ['allowances' => array_values(($alw[$r->id] ?? collect())->all())]);
    }

    /* PUT /hr/employees/{id}/shift   { shift_id (null = default shift), effective_from, reason } */
    public function setEmployeeShift(Request $request, int $id)
    {
        $this->guardEmployee($request, $id);
        $d = $request->validate($this->shiftRules());
        $e = Employee::findOrFail($id);
        DB::transaction(fn () => $this->applyShift($e, $d, $this->me($request)));
        return response()->json(['message' => 'Shift updated.']);
    }

    private function shiftRules(string $p = ''): array
    {
        return [
            "{$p}shift_id" => ['nullable', 'integer', 'exists:m_shift,id'], "{$p}effective_from" => ['nullable', 'date'], "{$p}reason" => ['nullable', 'string', 'max:255'],
        ];
    }

    private function applyShift(Employee $e, array $d, $me): void
    {
        EmployeeShiftLog::create([
            'employee_id' => $e->id, 'shift_id' => $d['shift_id'] ?? null, 'previous_shift_id' => $e->shift_id,
            'effective_from' => $d['effective_from'] ?? $this->now()->toDateString(), 'reason' => $d['reason'] ?? null,
            'changed_by' => $me,
        ]);
        $e->update(['shift_id' => $d['shift_id'] ?? null]);
    }

    /**
     * POST /hr/employees/{id}/salaries   add a rate (old rates stay as history).
     * is_default → the previous default ends the day before and m_employee.salary_month / salary_day are updated.
     */
    public function addSalary(Request $request, int $id)
    {
        $this->guardEmployee($request, $id);
        $d = $request->validate($this->salaryRules());
        $e = Employee::findOrFail($id);
        $row = DB::transaction(fn () => $this->insertSalary($e, $d, $this->me($request)));
        return response()->json(['message' => 'Salary saved.', 'salary' => $row]);
    }

    private function salaryRules(string $p = ''): array
    {
        return [
            "{$p}salary_type" => ['required', 'in:daily,monthly'],
            "{$p}daily_rate" => ['nullable', 'numeric', 'min:0', "required_if:{$p}salary_type,daily"],
            "{$p}monthly_rate" => ['nullable', 'numeric', 'min:0', "required_if:{$p}salary_type,monthly"],
            "{$p}allowance" => ['nullable', 'numeric', 'min:0'], "{$p}work_days_per_year" => ['nullable', 'numeric', 'min:200', 'max:366'],
            "{$p}description" => ['nullable', 'string', 'max:150'], "{$p}reason" => ['nullable', 'string', 'max:255'],
            "{$p}effective_from" => ['required', 'date'], "{$p}is_default" => ['boolean'],
            // company pays the employee share (not deducted from the employee)
            "{$p}hours_per_day" => ['nullable', 'numeric', 'min:1', 'max:24'],   // hourly rate = daily rate ÷ hours per day (8, 9 …)
            "{$p}exempt_sss" => ['boolean'], "{$p}exempt_philhealth" => ['boolean'], "{$p}exempt_pagibig" => ['boolean'],
            // allowances: meal, fuel, transportation … · amount per payroll · cutoff_id null = every cut-off
            "{$p}allowances" => ['nullable', 'array', 'max:20'],
            "{$p}allowances.*.name" => ['required', 'string', 'max:50'],
            "{$p}allowances.*.amount" => ['required', 'numeric', 'min:0'],
            "{$p}allowances.*.cutoff_id" => ['nullable', 'integer', 'exists:m_payroll_cutoff,id'],
        ];
    }

    /** table of the allowances of a salary rate */
    const SALARY_ALLOWANCES = 't_employee_salary_allowance';
    const EXEMPT_COLS = ['exempt_sss', 'exempt_philhealth', 'exempt_pagibig'];

    /** takes the allowances + exempt boxes out of the salary input (they are saved by saveSalaryExtras) */
    private function salaryExtras(array &$d): array
    {
        $x = ['allowances' => array_key_exists('allowances', $d) ? ($d['allowances'] ?? []) : null, 'exempt' => []];
        foreach (self::EXEMPT_COLS as $c) {
            if (array_key_exists($c, $d)) $x['exempt'][$c] = (bool) $d[$c];
            unset($d[$c]);
        }
        unset($d['allowances']);
        if (array_key_exists('hours_per_day', $d)) $x['exempt']['hours_per_day'] = (float) ($d['hours_per_day'] ?: 8);
        unset($d['hours_per_day']);
        return $x;
    }

    /** saves the allowances + exempt boxes of a salary rate · allowance (per month) = what the cut-offs pay in a month */
    private function saveSalaryExtras(EmployeeSalary $row, array $x): void
    {
        $table = (new EmployeeSalary)->getTable();
        $cols = array_filter($x['exempt'], fn ($v, $c) => Schema::hasColumn($table, $c), ARRAY_FILTER_USE_BOTH);   // only columns that exist
        if ($cols) DB::table($table)->where('id', $row->id)->update($cols);
        if ($x['allowances'] === null || !Schema::hasTable(self::SALARY_ALLOWANCES)) return;
        DB::table(self::SALARY_ALLOWANCES)->where('salary_id', $row->id)->delete();
        $now = now();
        $perMonth = 0.0;
        $cutoffs = max(1, (int) PayrollCutoff::query()->where('is_active', true)->count());
        foreach ($x['allowances'] as $a) {
            $amt = round((float) $a['amount'], 2);
            if ($amt <= 0 || trim((string) $a['name']) === '') continue;
            DB::table(self::SALARY_ALLOWANCES)->insert([
                'salary_id' => $row->id, 'employee_id' => $row->employee_id, 'name' => trim((string) $a['name']), 'amount' => $amt,
                'cutoff_id' => $a['cutoff_id'] ?? null, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $perMonth += empty($a['cutoff_id']) ? $amt * $cutoffs : $amt;   // every cut-off = paid in each cut-off of the month
        }
        DB::table($table)->where('id', $row->id)->update(['allowance' => round($perMonth, 2)]);
    }

    private function insertSalary(Employee $e, array $d, $me): EmployeeSalary
    {
        $days = (float) ($d['work_days_per_year'] ?? 313);
        // if ($d['salary_type'] === 'monthly') $d['daily_rate'] = $d['daily_rate'] ?? round($d['monthly_rate'] * 12 / $days, 2);
        // if ($d['salary_type'] === 'daily') $d['monthly_rate'] = $d['monthly_rate'] ?? round($d['daily_rate'] * $days / 12, 2);
        // monthly = daily × 20 days · daily = monthly ÷ 20
        if ($d['salary_type'] === 'monthly') $d['daily_rate'] = $d['daily_rate'] ?? round($d['monthly_rate'] / self::DAYS_PER_MONTH, 2);
        if ($d['salary_type'] === 'daily') $d['monthly_rate'] = $d['monthly_rate'] ?? round($d['daily_rate'] * self::DAYS_PER_MONTH, 2);
        $extras = $this->salaryExtras($d);
        $row = EmployeeSalary::create($d + [
            'employee_id' => $e->id, 'work_days_per_year' => $days, 'is_default' => false, 'status' => 'approved',
            'approved_by' => $me, 'approved_at' => $this->now(), 'created_by' => $me,
        ]);
        $this->saveSalaryExtras($row, $extras);
        if (!empty($d['is_default']) || !EmployeeSalary::query()->where('employee_id', $e->id)->where('is_default', true)->exists()) {
            $this->makeDefaultSalary($row);
        }
        return $row->fresh();
    }

    /* PUT /hr/salaries/{id}/default */
    public function setDefaultSalary(int $id)
    {
        $this->guardEmployee(request(), (int) EmployeeSalary::query()->whereKey($id)->value('employee_id'));
        DB::transaction(fn () => $this->makeDefaultSalary(EmployeeSalary::findOrFail($id)));
        return response()->json(['message' => 'Default salary updated.']);
    }

    /* PUT /hr/salaries/{id}   fix a saved rate (wrong amount / date / description) · the default rate also updates m_employee */
    public function updateSalary(Request $request, int $id)
    {
        $row = EmployeeSalary::findOrFail($id);
        $this->guardEmployee($request, (int) $row->employee_id);
        $d = $request->validate($this->salaryRules());
        DB::transaction(function () use ($row, $d) {
            $days = (float) ($d['work_days_per_year'] ?? $row->work_days_per_year ?? 313);
            if ($d['salary_type'] === 'monthly') $d['daily_rate'] = round((float) $d['monthly_rate'] / self::DAYS_PER_MONTH, 2);
            if ($d['salary_type'] === 'daily') $d['monthly_rate'] = round((float) $d['daily_rate'] * self::DAYS_PER_MONTH, 2);
            $makeDefault = !empty($d['is_default']) && !$row->is_default;
            unset($d['is_default']);                              // default is changed only by makeDefaultSalary
            $extras = $this->salaryExtras($d);
            $row->update($d + ['work_days_per_year' => $days, 'allowance' => $d['allowance'] ?? 0]);
            $this->saveSalaryExtras($row, $extras);
            if ($makeDefault) {
                $this->makeDefaultSalary($row->fresh());
            } elseif ($row->is_default) {
                Employee::query()->whereKey($row->employee_id)->update(['salary_month' => $row->monthly_rate, 'salary_day' => $row->daily_rate]);
            }
        });
        return response()->json(['message' => 'Salary updated.', 'salary' => $row->fresh()]);
    }

    private function makeDefaultSalary(EmployeeSalary $row): void
    {
        $from = CarbonImmutable::parse($row->effective_from, self::TZ);

        EmployeeSalary::query()
            ->where('employee_id', $row->employee_id)
            ->where('is_default', true)
            ->where('id', '!=', $row->id)
            ->each(function (EmployeeSalary $old) use ($from) {
                $old->update([
                    'is_default'   => false,
                    'effective_to' => $old->effective_to ?? $from->subDay()->toDateString(),
                ]);
            });

        $row->update(['is_default' => true, 'effective_to' => null]);

        Employee::query()->whereKey($row->employee_id)->update([
            'salary_month' => $row->monthly_rate,
            'salary_day'   => $row->daily_rate,
        ]);
    }

    /* POST /hr/employees/{id}/banks   PUT /hr/banks/{bankId}   DELETE /hr/banks/{bankId} */
    public function saveBank(Request $request, ?int $id = null, ?int $bankId = null)
    {
        $this->guardEmployee($request, (int) ($id ?: EmployeeBank::query()->whereKey($bankId)->value('employee_id')));
        $d = $request->validate($this->bankRules());
        $bank = DB::transaction(fn () => $this->putBank($d, $id, $bankId, $this->me($request)));
        return response()->json(['message' => 'Bank account saved.', 'bank' => $bank]);
    }

    private function bankRules(string $p = ''): array
    {
        return [
            "{$p}bank_name" => ['required', 'string', 'max:100'], "{$p}branch" => ['nullable', 'string', 'max:100'],
            "{$p}account_name" => ['required', 'string', 'max:150'], "{$p}account_no" => ['required', 'string', 'max:50'],
            "{$p}account_type" => ['nullable', 'string', 'max:20'], "{$p}is_default" => ['boolean'], "{$p}is_active" => ['boolean'],
        ];
    }

    private function putBank(array $d, ?int $id, ?int $bankId, $me): EmployeeBank
    {
        $bank = $bankId ? EmployeeBank::findOrFail($bankId) : new EmployeeBank(['employee_id' => $id, 'created_by' => $me]);
        $bank->fill($d)->save();
        $first = !EmployeeBank::query()->where('employee_id', $bank->employee_id)->where('id', '!=', $bank->id)->where('is_default', true)->exists();
        if (!empty($d['is_default']) || $first) {
            EmployeeBank::query()->where('employee_id', $bank->employee_id)->where('id', '!=', $bank->id)->update(['is_default' => false]);
            $bank->update(['is_default' => true]);
        }
        return $bank->fresh();
    }

    public function updateBank(Request $request, int $bankId)
    {
        return $this->saveBank($request, null, $bankId);
    }

    public function deleteBank(int $bankId)
    {
        $this->guardEmployee(request(), (int) EmployeeBank::query()->whereKey($bankId)->value('employee_id'));
        EmployeeBank::findOrFail($bankId)->update(['is_active' => false, 'is_default' => false]);
        return response()->json(['message' => 'Bank account removed.']);
    }

    /* PUT /hr/employees/{id}/leave-credits   { year, leave_type_id, allowed_days, carried_over } */
    public function saveLeaveCredit(Request $request, int $id)
    {
        $this->guardEmployee($request, $id);
        $d = $request->validate($this->creditRules());
        $row = $this->putCredit($id, $d, $this->me($request));
        return response()->json(['message' => 'Leave credit saved.', 'credit' => $row]);
    }

    private function creditRules(string $p = ''): array
    {
        return [
            "{$p}year" => ['required', 'integer', 'min:2000'], "{$p}leave_type_id" => ['required', 'integer', 'exists:m_leave_type,id'],
            "{$p}allowed_days" => ['required', 'numeric', 'min:0', 'max:366'], "{$p}carried_over" => ['nullable', 'numeric', 'min:0', 'max:366'],
        ];
    }

    private function putCredit(int $id, array $d, $me): EmployeeLeaveCredit
    {
        return EmployeeLeaveCredit::updateOrCreate(
            ['employee_id' => $id, 'leave_type_id' => $d['leave_type_id'], 'year' => $d['year']],
            ['allowed_days' => $d['allowed_days'], 'carried_over' => $d['carried_over'] ?? 0, 'created_by' => $me]
        );
    }

    /* POST /hr/leave-credits/generate   { year }  every active employee gets each leave type's default days (existing rows are kept) */
    public function generateLeaveCredits(Request $request)
    {
        $d = $request->validate(['year' => ['required', 'integer', 'min:2000']]);
        $types = LeaveType::query()->where('is_active', true)->where('default_days', '>', 0)->get();
        $made = 0;
        foreach (Employee::query()->where('is_active', 1)->pluck('id') as $empId) {
            foreach ($types as $t) {
                $row = EmployeeLeaveCredit::firstOrCreate(
                    ['employee_id' => $empId, 'leave_type_id' => $t->id, 'year' => $d['year']],
                    ['allowed_days' => $t->default_days, 'created_by' => $this->me($request)]
                );
                if ($row->wasRecentlyCreated) $made++;
            }
        }
        return response()->json(['message' => "{$made} leave credit(s) created."]);
    }

    /* =====================================================================
       ATTENDANCE
       ===================================================================== */

    /* GET /hr/attendance?from=&to=&employee_id= */
    public function attendance(Request $request)
    {
        $d = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from'], 'employee_id' => ['nullable', 'integer']]);
        return response()->json(Attendance::query()->with('employee:id,last_name,first_name,middle_name', 'shift:id,code,name')
            ->whereBetween('work_date', [$d['from'], $d['to']])
            ->when($d['employee_id'] ?? null, fn ($q, $v) => $q->where('employee_id', $v))
            ->orderByDesc('work_date')->orderBy('time_in')->get()); // latest date first, earliest time in first
    }

    /* POST /hr/attendance   manual entry / correction of a day (punches as "YYYY-MM-DD HH:MM") */
    public function saveAttendance(Request $request)
    {
        $d = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:m_employee,id'], 'work_date' => ['required', 'date'],
            'shift_id' => ['nullable', 'integer', 'exists:m_shift,id'],
            'time_in' => ['nullable', 'date'], 'break_in' => ['nullable', 'date'], 'break_out' => ['nullable', 'date'], 'time_out' => ['nullable', 'date'],
            'status' => ['nullable', 'in:present,absent,on_leave,half_day,holiday,rest_day'], 'remarks' => ['nullable', 'string', 'max:255'],
            'id' => ['nullable', 'integer'],                                           // editing a saved day: its date can be changed
        ]);
        if (!empty($d['id'])) {
            // the saved day moves to the new work date (only when that employee has nothing on that date yet)
            $row = Attendance::query()->where('employee_id', $d['employee_id'])->findOrFail($d['id']);
            if ($row->payroll_run_id) abort(422, 'This day is already in an approved payroll.');
            $taken = Attendance::query()->where('employee_id', $d['employee_id'])->whereDate('work_date', $d['work_date'])->where('id', '!=', $row->id)->exists();
            if ($taken) abort(422, 'This employee already has attendance on ' . CarbonImmutable::parse($d['work_date'])->format('M d, Y') . '. Open that day instead.');
            $row->work_date = $d['work_date'];
        } else {
            $row = Attendance::firstOrNew(['employee_id' => $d['employee_id'], 'work_date' => $d['work_date']]);
        }
        unset($d['id']);
        if ($row->payroll_run_id) abort(422, 'This day is already in an approved payroll.');
        $row->fill($d + ['source' => 'manual', 'updated_by' => $this->me($request)]);
        if (!$row->exists) $row->created_by = $this->me($request);
        $shift = !empty($d['shift_id']) ? Shift::find($d['shift_id']) : $this->attendanceCalc->shiftOf(Employee::find($d['employee_id']));
        $this->attendanceCalc->compute($row, $shift);
        // HALF DAY chosen on the entry: kept (the times don't change it back) · pays half a day,
        //   so the missing half is not deducted again as late / undertime
        if (($d['status'] ?? null) === 'half_day') {
            $row->status = 'half_day';
            $row->late_minutes = 0;
            $row->undertime_minutes = 0;
            $row->overbreak_minutes = 0;
        }
        $row->save();
        return response()->json(['message' => 'Attendance saved.', 'attendance' => $row->fresh()]);
    }

    /* =====================================================================
       BIOMETRIC  (TXT from the device → preview → submit)
       ===================================================================== */

    /* GET /hr/biometric/map   EnNo → employee */
    public function biometricMap()
    {
        $rows = BiometricMap::query()->with('employee:id,last_name,first_name,middle_name,suffix')->orderByRaw('CAST(en_no AS UNSIGNED)')->get();
        return response()->json($rows->map(fn ($m) => [
            'id' => $m->id, 'en_no' => $m->en_no, 'employee_id' => $m->employee_id, 'device_name' => $m->device_name,
            'employee' => $m->employee?->full_name ?? '(employee not found)',
        ]));
    }

    /* POST /hr/biometric/map   { en_no, employee_id, device_name? }  add or change */
    public function saveBiometricMap(Request $request)
    {
        $d = $request->validate([
            'en_no' => ['required', 'string', 'max:20'], 'employee_id' => ['required', 'integer', 'exists:m_employee,id'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);
        $taken = BiometricMap::query()->where('employee_id', $d['employee_id'])->where('en_no', '!=', $d['en_no'])->value('en_no');
        if ($taken) abort(422, "This employee already has EnNo {$taken}.");
        BiometricMap::updateOrCreate(['en_no' => $d['en_no']], $d + ['created_by' => $this->me($request)]);
        BiometricLog::query()->where('en_no', $d['en_no'])->update(['employee_id' => $d['employee_id']]);
        return response()->json(['message' => "EnNo {$d['en_no']} saved."]);
    }

    /* DELETE /hr/biometric/map/{id} */
    public function deleteBiometricMap(int $id)
    {
        BiometricMap::findOrFail($id)->delete();
        return response()->json(['message' => 'EnNo removed.']);
    }

    /* POST /hr/biometric/preview   { rows: [{ en_no, name, mode, at: "Y-m-d H:i:s" }] }  nothing is saved */
    public function biometricPreview(Request $request)
    {
        $request->validate(['rows' => ['required', 'array', 'max:100000']]);
        @set_time_limit(300);
        return response()->json(app(BiometricImporter::class)->preview($request->input('rows')));
    }

    /* POST /hr/biometric/import   { rows }  new days are added, days already there are updated */
    public function biometricImport(Request $request)
    {
        $request->validate(['rows' => ['required', 'array', 'max:100000']]);
        @set_time_limit(300);
        $r = app(BiometricImporter::class)->import($request->input('rows'), $this->me($request));
        return response()->json(['message' => "Biometric saved: {$r['created']} new day(s), {$r['updated']} updated"
            . ($r['skipped_locked'] ? ", {$r['skipped_locked']} in an approved payroll not changed" : '') . '.', 'result' => $r]);
    }

    /* GET /hr/attendance/today   my attendance today (or last night's open overnight shift) for the punch clock */
    public function myToday(Request $request)
    {
        $me = $this->me($request);
        if (!$me) return response()->json(['attendance' => null, 'message' => 'No employee linked to your login.']);
        $now = $this->now();
        $open = Attendance::query()->where('employee_id', $me)->whereNotNull('time_in')->whereNull('time_out')
            ->whereDate('work_date', $now->subDay()->toDateString())->first();
        $row = $open ?? Attendance::query()->where('employee_id', $me)->whereDate('work_date', $now->toDateString())->first();
        $shift = $this->attendanceCalc->shiftOf(Employee::findOrFail($me));
        return response()->json(['attendance' => $row, 'shift' => $shift]);
    }

    /* POST /hr/attendance/punch   { employee_id?, type: time_in | break_in | break_out | time_out }  — now, Philippine time */
    public function punch(Request $request)
    {
        $d = $request->validate([
            'employee_id' => ['nullable', 'integer', 'exists:m_employee,id'], 'type' => ['required', 'in:time_in,break_in,break_out,time_out'],
            'source' => ['nullable', 'in:biometric,manual,mobile,web'],
        ]);
        $empId = $d['employee_id'] ?? $this->me($request) ?? abort(422, 'No employee linked to your login.');
        $e = Employee::findOrFail($empId);
        $now = $this->now();
        $shift = $this->attendanceCalc->shiftOf($e);

        // the work date: today, or yesterday when an overnight shift started yesterday and is still open
        $workDate = $now->toDateString();
        if ($d['type'] !== 'time_in') {
            $open = Attendance::query()->where('employee_id', $empId)->whereNotNull('time_in')->whereNull('time_out')
                ->whereBetween('work_date', [$now->subDay()->toDateString(), $now->toDateString()])->orderByDesc('work_date')->first();
            if ($open) $workDate = \Carbon\Carbon::parse($open->work_date)->toDateString();
        }
        $row = Attendance::firstOrNew(['employee_id' => $empId, 'work_date' => $workDate]);
        if ($row->{$d['type']}) abort(422, ucwords(str_replace('_', ' ', $d['type'])) . ' is already recorded today.');
        if ($d['type'] !== 'time_in' && !$row->time_in) abort(422, 'Time in first.');
        $row->{$d['type']} = $now;
        $row->source = $d['source'] ?? 'web';
        if (!$row->exists) $row->created_by = $this->me($request);
        $this->attendanceCalc->compute($row, $shift)->save();
        return response()->json(['message' => ucwords(str_replace('_', ' ', $d['type'])) . ' ' . $now->format('h:i A'), 'attendance' => $row->fresh()]);
    }

    /* POST /hr/attendance/recompute   { from, to }  after a shift / holiday / night-diff change */
    public function recomputeAttendance(Request $request)
    {
        $d = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from']]);
        $n = 0;
        Attendance::query()->whereBetween('work_date', [$d['from'], $d['to']])->whereNull('payroll_run_id')
            ->chunkById(500, function ($rows) use (&$n) {
                /** @var \Illuminate\Support\Collection<int, \App\Models\Attendance> $rows */
                foreach ($rows as $row) {
                    $this->attendanceCalc->compute($row)->save();
                    $n++;
                }
            });
        return response()->json(['message' => "{$n} day(s) recomputed."]);
    }

    /* =====================================================================
       OVERTIME (with approval)
       ===================================================================== */

    /* GET /hr/overtime?status=&employee_id=&from=&to= */
    public function overtime(Request $request)
    {
        return response()->json(Overtime::query()->with('employee:id,last_name,first_name', 'approver:id,last_name,first_name')
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($request->query('employee_id'), fn ($q, $v) => $q->where('employee_id', $v))
            ->when($request->query('from'), fn ($q, $v) => $q->where('work_date', '>=', $v))
            ->when($request->query('to'), fn ($q, $v) => $q->where('work_date', '<=', $v))
            ->orderByDesc('work_date')->limit(1000)->get());
    }

    /* POST /hr/overtime   { employee_id?, work_date, time_start, time_end, pay_rate_code?, reason } */
    public function fileOvertime(Request $request)
    {
        $d = $request->validate([
            'employee_id' => ['nullable', 'integer', 'exists:m_employee,id'], 'work_date' => ['required', 'date'],
            'time_start' => ['required', 'date'], 'time_end' => ['required', 'date', 'after:time_start'],
            'pay_rate_code' => ['nullable', 'string', 'exists:m_pay_rate,code'], 'reason' => ['required', 'string', 'max:255'],
        ]);
        $empId = $d['employee_id'] ?? $this->me($request) ?? abort(422, 'No employee linked to your login.');
        $start = CarbonImmutable::parse($d['time_start'], self::TZ);
        $end = CarbonImmutable::parse($d['time_end'], self::TZ);
        $row = Overtime::create($d + [
            'employee_id' => $empId, 'minutes' => (int) $start->diffInMinutes($end), 'status' => 'pending', 'created_by' => $this->me($request),
        ]);
        return response()->json(['message' => 'Overtime filed.', 'overtime' => $row]);
    }

    /* PUT /hr/overtime/{id}/{action}   action = approve | reject | cancel   { remarks, minutes? (approved minutes) } */
    public function decideOvertime(Request $request, int $id, string $action)
    {
        abort_unless(in_array($action, ['approve', 'reject', 'cancel'], true), 404);
        $d = $request->validate(['remarks' => ['nullable', 'string', 'max:255'], 'minutes' => ['nullable', 'integer', 'min:1']]);
        $ot = Overtime::findOrFail($id);
        if ($ot->status !== 'pending' && $action !== 'cancel') abort(422, "This overtime is already {$ot->status}.");
        if ($ot->payroll_run_id) abort(422, 'This overtime is already paid.');
        $ot->update([
            'status' => ['approve' => 'approved', 'reject' => 'rejected', 'cancel' => 'cancelled'][$action],
            'minutes' => $action === 'approve' && !empty($d['minutes']) ? $d['minutes'] : $ot->minutes,
            'approved_by' => $this->me($request), 'approved_by_name' => $this->loginName($request), 'approved_at' => $this->now(), 'approver_remarks' => $d['remarks'] ?? null,
        ]);
        if ($att = Attendance::query()->where('employee_id', $ot->employee_id)->whereDate('work_date', $ot->work_date)->first()) {
            $this->attendanceCalc->compute($att)->save();
        }
        return response()->json(['message' => 'Overtime ' . $ot->status . '.']);
    }

    /* =====================================================================
       LEAVE (with approval, against the employee's leave credit)
       ===================================================================== */

    /* GET /hr/leaves?status=&employee_id=&year= */
    public function leaves(Request $request)
    {
        return response()->json(LeaveRequest::query()->with('employee:id,last_name,first_name', 'leaveType:id,code,name', 'approver:id,last_name,first_name')
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($request->query('employee_id'), fn ($q, $v) => $q->where('employee_id', $v))
            ->when($request->query('year'), fn ($q, $v) => $q->whereYear('date_from', $v))
            ->orderByDesc('date_from')->limit(1000)->get());
    }

    /* POST /hr/leaves   { employee_id?, leave_type_id, date_from, date_to, is_half_day, half_day_part, reason } */
    public function fileLeave(Request $request)
    {
        $d = $request->validate([
            'employee_id' => ['nullable', 'integer', 'exists:m_employee,id'], 'leave_type_id' => ['required', 'integer', 'exists:m_leave_type,id'],
            'date_from' => ['required', 'date'], 'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'is_half_day' => ['boolean'], 'half_day_part' => ['nullable', 'in:AM,PM'], 'reason' => ['required', 'string', 'max:255'],
            'attachment' => ['nullable', 'string', 'max:255'],
        ]);
        $empId = $d['employee_id'] ?? $this->me($request) ?? abort(422, 'No employee linked to your login.');
        // BW Birthday Work / FW Fiesta Work: can be on a rest day too (he works on his rest day) → every calendar day counts
        $isWorkType = in_array(strtoupper((string) LeaveType::whereKey($d['leave_type_id'])->value('code')), ['BW', 'FW'], true);
        $days = !empty($d['is_half_day']) ? 0.5
            : ($isWorkType ? (float) (CarbonImmutable::parse($d['date_from'])->diffInDays(CarbonImmutable::parse($d['date_to'])) + 1)
                           : $this->workingDays(Employee::findOrFail($empId), $d['date_from'], $d['date_to']));
        if ($days <= 0) abort(422, 'There are no working days in that range.');
        $this->checkCredit($empId, (int) $d['leave_type_id'], (int) substr($d['date_from'], 0, 4), $days);

        $row = LeaveRequest::create($d + ['employee_id' => $empId, 'days' => $days, 'status' => 'pending', 'created_by' => $this->me($request)]);
        return response()->json(['message' => "Leave filed ({$days} day(s)).", 'leave' => $row]);
    }

    /* PUT /hr/leaves/{id}/{action}   action = approve | reject | cancel */
    public function decideLeave(Request $request, int $id, string $action)
    {
        abort_unless(in_array($action, ['approve', 'reject', 'cancel'], true), 404);
        $d = $request->validate(['remarks' => ['nullable', 'string', 'max:255']]);
        $leave = LeaveRequest::with('leaveType')->findOrFail($id);
        if ($action !== 'cancel' && $leave->status !== 'pending') abort(422, "This leave is already {$leave->status}.");

        DB::transaction(function () use ($leave, $action, $d, $request) {
            $dateFrom = CarbonImmutable::parse($leave->date_from);
            $dateTo   = CarbonImmutable::parse($leave->date_to);

            $year = $dateFrom->year;
            $wasApproved = $leave->status === 'approved';
            if ($action === 'approve') $this->checkCredit($leave->employee_id, $leave->leave_type_id, $year, (float) $leave->days);

            $leave->update([
                'status' => ['approve' => 'approved', 'reject' => 'rejected', 'cancel' => 'cancelled'][$action],
                'approved_by' => $this->me($request), 'approved_by_name' => $this->loginName($request), 'approved_at' => $this->now(), 'approver_remarks' => $d['remarks'] ?? null,
            ]);
            // used days on the credit
            $credit = EmployeeLeaveCredit::query()->where('employee_id', $leave->employee_id)->where('leave_type_id', $leave->leave_type_id)->where('year', $year)->first();
            if ($credit && $action === 'approve') $credit->increment('used_days', (float) $leave->days);
            if ($credit && $action === 'cancel' && $wasApproved) $credit->decrement('used_days', (float) $leave->days);

            // attendance of those days
            $status = $action === 'approve' ? 'on_leave' : null;
            for ($day = $dateFrom; $day->lessThanOrEqualTo($dateTo); $day = $day->addDay()) {
                $att = Attendance::firstOrNew(['employee_id' => $leave->employee_id, 'work_date' => $day->toDateString()]);
                if ($att->payroll_run_id || $att->time_in) continue;
                if ($status) { $att->status = $status; $att->remarks = $leave->leaveType?->code; $this->attendanceCalc->compute($att)->save(); }
                elseif ($att->exists && $att->status === 'on_leave') { $att->status = 'absent'; $this->attendanceCalc->compute($att)->save(); }
            }
        });
        return response()->json(['message' => 'Leave ' . $leave->fresh()->status . '.']);
    }

    /** working days of an employee between two dates (shift work days, holidays skipped) */
    private function workingDays(Employee $e, string $from, string $to): float
    {
        $shift = $this->attendanceCalc->shiftOf($e);
        $days = 0;
        for ($d = CarbonImmutable::parse($from); $d->lessThanOrEqualTo(CarbonImmutable::parse($to)); $d = $d->addDay()) {
            if (!$shift || $this->attendanceCalc->dayType($shift, $d->toDateString()) === 'regular') $days++;
        }
        return (float) $days;
    }

    /** the employee must have enough credit for a paid leave type */
    private function checkCredit(int $empId, int $typeId, int $year, float $days): void
    {
        $type = LeaveType::findOrFail($typeId);
        if (!$type->is_paid) return;
        $credit = EmployeeLeaveCredit::query()->where('employee_id', $empId)->where('leave_type_id', $typeId)->where('year', $year)->first();
        $remaining = $credit ? $credit->remaining_days : 0;
        if ($days > $remaining + 0.001) abort(422, "Not enough {$type->name} credit: {$remaining} day(s) left, {$days} asked.");
    }

    /* =====================================================================
       PAYROLL
       ===================================================================== */

    /* GET /hr/payroll?year= */
    public function payrollRuns(Request $request)
    {
        $year = (int) ($request->query('year') ?: $this->now()->year);
        return response()->json(PayrollRun::query()->whereYear('period_to', $year)->orderByDesc('period_from')->orderByDesc('id')->get());
    }

    /* =====================================================================
       EMPLOYEE PROFILE (m_employee): add / edit
       ===================================================================== */

    /** lookup tables of the employee form: [key => [model, fallback table]] */
    private const EMP_LOOKUPS = [
        'designations'        => ['App\Models\UserType', 'm_user_type'],
        'employment_statuses' => ['App\Models\EmploymentStatus', 'm_employment_status'],
        'civil_statuses'      => ['App\Models\CivilStatus', 'm_civil_status'],
        'religions'           => ['App\Models\Religion', 'm_religion'],
        'citizenships'        => ['App\Models\Citizenship', 'm_citizenship'],
        'provinces'           => ['App\Models\Province', 'm_province'],
        'cities'              => ['App\Models\CityMun', 'm_city_mun'],
        'barangays'           => ['App\Models\Barangay', 'm_barangay'],
    ];

    private function lookupTable(string $key): ?string
    {
        [$model, $table] = self::EMP_LOOKUPS[$key];
        $t = class_exists($model) ? (new $model)->getTable() : $table;
        return Schema::hasTable($t) ? $t : null;
    }

    /** primary key of a lookup table (the model's key, else id, else the first column) */
    private function lookupKey(string $key, string $table): string
    {
        [$model] = self::EMP_LOOKUPS[$key];
        $cols = Schema::getColumnListing($table);
        $pk = class_exists($model) ? (new $model)->getKeyName() : 'id';
        return in_array($pk, $cols, true) ? $pk : (in_array('id', $cols, true) ? 'id' : $cols[0]);
    }

    /**
     * the column to show of a lookup table:
     *   a known name (name, description, provDesc, citymunDesc, brgyDesc …) → any column with "desc" / "name" / "title"
     *   → the first text column that is not a code / id
     */
    private function labelColumn(string $table, string $pk): string
    {
        $cols = collect(Schema::getColumns($table));
        $names = $cols->pluck('name');
        $lower = $names->mapWithKeys(fn ($n) => [strtolower($n) => $n]);
        foreach (['name', 'description', 'title', 'provdesc', 'citymundesc', 'brgydesc', 'province_name', 'city_name', 'citymun_name', 'barangay_name', 'brgy_name',
            'province', 'city_mun', 'citymun', 'city', 'municipality', 'barangay', 'brgy', 'status', 'religion', 'citizenship', 'nationality', 'type', 'user_type'] as $want) {
            if (isset($lower[$want]) && $lower[$want] !== $pk) return $lower[$want];
        }
        $isKey = fn ($n) => $n === $pk || preg_match('/(^id$|_id$|id$|code$|_code|^code|psgc|reg|created|updated|deleted)/i', $n);
        $hit = $names->first(fn ($n) => !$isKey($n) && preg_match('/desc|name|title|label/i', $n));
        if ($hit) return $hit;
        $text = $cols->first(fn ($c) => !$isKey($c['name']) && preg_match('/char|text|string/i', (string) ($c['type_name'] ?? $c['type'] ?? '')));
        return $text['name'] ?? $pk;
    }

    /** value + label of a lookup table */
    private function lookupRows(string $key, ?callable $where = null, int $limit = 3000): array
    {
        $table = $this->lookupTable($key);
        if (!$table) return [];
        $pk = $this->lookupKey($key, $table);
        $label = $this->labelColumn($table, $pk);
        $q = DB::table($table)->select(DB::raw("`{$pk}` as v"), DB::raw("`{$label}` as label"));
        if ($where) $where($q, Schema::getColumnListing($table), $pk);
        return $q->orderBy($label)->limit($limit)->get()
            ->map(fn ($r) => ['value' => is_numeric($r->v) ? (int) $r->v : $r->v, 'label' => trim((string) $r->label) !== '' ? trim((string) $r->label) : (string) $r->v])->all();
    }

    /* GET /hr/employee-lookups   everything the employee form needs (cities / barangays come by parent) */
    public function employeeLookups(Request $request)
    {
        $out = [];
        foreach (['designations', 'employment_statuses', 'civil_statuses', 'religions', 'citizenships', 'provinces'] as $key) {
            $out[$key] = $this->lookupRows($key);
        }
        $out['companies'] = ClientAccount::query()->get(['id', 'branch_code', 'trade_name'])
            ->map(fn ($a) => ['value' => $a->id, 'label' => trim((string) $a->trade_name) ?: trim((string) $a->branch_code)])
            ->sortBy('label')->values();
        $out['shifts'] = Shift::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($x) => ['value' => $x->id, 'label' => $x->name]);
        // Work → Company on the form: my client's accounts (MAIN + branches) · default = my own company
        $out['my_companies'] = collect($this->myCompanies($request))->map(fn ($l, $id) => ['value' => $id, 'label' => $l])->values();
        $out['my_company'] = $this->myCompany($request);
        // client / client staff login: only its own branch (no other client's names)
        $scope = $this->branchScope($request);
        if ($scope !== null) {
            $out['companies'] = collect($out['companies'])->filter(fn ($c) => (int) $c['value'] === $scope)->values();
            $out['my_companies'] = $out['companies'];
            $out['my_company'] = $scope;
        }
        return response()->json($out);
    }

    /* GET /hr/places/{kind}?parent=   kind = cities (parent = province) | barangays (parent = city) */
    public function places(Request $request, string $kind)
    {
        abort_unless(in_array($kind, ['cities', 'barangays'], true), 404);
        return response()->json($this->placeRows($kind, (string) $request->query('parent')));
    }

    /** cities of a province / barangays of a city ("all" = every one) */
    private function placeRows(string $kind, string $parent): array
    {
        if ($parent === '') return [];
        // the parent: province of a city · city of a barangay
        [$parentKey, $idCol, $codeCol] = $kind === 'cities'
            ? ['provinces', '/^(province|prov)_?id$/i', '/^(province|prov)_?code$/i']
            : ['cities', '/^(city|citymun|city_mun|municipality|mun)_?id$/i', '/^(city|citymun|city_mun|municipality|mun)_?code$/i'];

        return $this->lookupRows($kind, function ($q, $cols, $pk) use ($parent, $parentKey, $idCol, $codeCol) {
            if ($parent === 'all') return;
            // 1) linked by the parent's id (province_id …)
            $col = collect($cols)->first(fn ($c) => $c !== $pk && preg_match($idCol, $c));
            if ($col) { $q->where($col, $parent); return; }
            // 2) linked by the parent's code (provCode, citymunCode … as in the PSGC tables)
            $col = collect($cols)->first(fn ($c) => preg_match($codeCol, $c));
            $pt = $this->lookupTable($parentKey);
            if ($col && $pt) {
                $pcode = collect(Schema::getColumnListing($pt))->first(fn ($c) => preg_match($codeCol, $c));
                $code = $pcode ? DB::table($pt)->where($this->lookupKey($parentKey, $pt), $parent)->value($pcode) : null;
                $q->where($col, $code ?? '__none__');
                return;
            }
            $q->whereRaw('1 = 0'); // no link column found
        });
    }

    /** com_id of a new employee = the logged-in user's com_id – nothing is added to m_client_account */
    private function userComId(Request $request): int
    {
        $com = (int) $this->userComIdOrNull($request);
        abort_if($com <= 0, 422, 'Your login has no com_id, so the employee can\'t be added. Ask IT to set m_user_staff.comid for your account.');
        return $com;
    }

    /** the logged-in user's com_id: m_user_staff.comid, else the com_id of his own employee record */
    private function userComIdOrNull(Request $request): ?int
    {
        $u = $request->user();
        if (!$u) return null;
        $com = (int) ($u->comid ?? 0);
        if ($com <= 0 && Schema::hasTable('m_user_staff') && Schema::hasColumn('m_user_staff', 'comid')) {
            $com = (int) DB::table('m_user_staff')->where('id', $u->id ?? 0)->value('comid');
        }
        if ($com <= 0 && !empty($u->employee_id)) {
            $com = (int) DB::table('m_employee')->where('id', $u->employee_id)->value('com_id');
        }
        return $com > 0 ? $com : null;
    }

    /** the logged-in user's own company: company_caid of his employee record (m_employee.com_id = his comid) */
    private function myCompany(Request $request): ?int
    {
        $com = $this->userComIdOrNull($request);
        if (!$com) return null;
        $caid = (int) DB::table('m_employee')->where('com_id', $com)->whereNotNull('company_caid')->orderByDesc('is_active')->value('company_caid');
        return $caid > 0 ? $caid : null;
    }

    /**
     * Company dropdown: every ACTIVE client account of the same client as my company (same client_num)
     *   e.g. Angelo → MAIN 00000 IGB ACCOUNTING … and all its branches (00001 ICB CONSTRUCTION SUPPLIES …)
     * → [id => "MAIN 00000 – IGB ACCOUNTING AND BUSINESS CONSULTANCY"]   (empty = no company of my own → all)
     */
    private function myCompanies(Request $request): array
    {
        $mine = $this->myCompany($request);
        if (!$mine) return [];
        $num = DB::table('m_client_account')->where('id', $mine)->value('client_num');
        $q = ClientAccount::query();
        ($num !== null && $num !== '') ? $q->where('client_num', $num) : $q->whereKey($mine);
        // active accounts only
        $active = collect(['is_active', 'active'])->first(fn ($c) => Schema::hasColumn('m_client_account', $c));
        if ($active) $q->where($active, 1);
        return $q->get(['id', 'branch_code', 'branch_type', 'trade_name'])
            ->sortBy(fn ($a) => [strtoupper((string) $a->branch_type) === 'MAIN' ? 0 : 1, (string) $a->branch_code, (string) $a->trade_name])
            ->mapWithKeys(fn ($a) => [(int) $a->id => trim(implode(' ', array_filter([strtoupper((string) $a->branch_type), (string) $a->branch_code])) . ' – ' . trim((string) $a->trade_name), ' –')])
            ->all();
    }

    /** a company picked on the form must be one of myCompanies() */
    private function checkCompany(Request $request, $caid): void
    {
        if ($caid === null || $caid === '') return;
        $list = $this->myCompanies($request);
        abort_if($list && !array_key_exists((int) $caid, $list), 422, 'That company is not one of your client accounts.');
    }

    /**
     * POST /hr/employees   add an employee, all in one save:
     *   profile fields + optional shift {…} · salary {…} · banks [{…}] · leave_credits [{…}] · photo (data URL → S3)
     *   everything but the photo is one transaction (nothing is saved when one part fails)
     *   com_id = the logged-in user's com_id (no new m_client_account row)
     */
    public function createEmployee(Request $request)
    {
        $rules = $this->employeeRules();
        $extra = ['shift' => ['nullable', 'array'], 'salary' => ['nullable', 'array'], 'banks' => ['nullable', 'array', 'max:10'],
            'leave_credits' => ['nullable', 'array', 'max:50'], 'photo' => ['nullable', 'string']];
        if ($request->filled('shift')) $extra += $this->shiftRules('shift.');
        if ($request->filled('salary')) $extra += $this->salaryRules('salary.');
        if ($request->filled('banks')) $extra += $this->bankRules('banks.*.');
        if ($request->filled('leave_credits')) $extra += $this->creditRules('leave_credits.*.');
        $d = $request->validate($rules + $extra, [], [
            'salary.monthly_rate' => 'monthly rate', 'salary.daily_rate' => 'daily rate', 'salary.effective_from' => 'salary effective date',
            'banks.*.bank_name' => 'bank', 'banks.*.account_name' => 'account name', 'banks.*.account_no' => 'account no.',
            'leave_credits.*.leave_type_id' => 'leave type', 'leave_credits.*.allowed_days' => 'allowed days',
        ]);
        $profile = array_intersect_key($d, $rules);
        $me = $this->me($request);

        // branch page (FEMS → Employees) / client login: company = the branch at the top, com_id = that branch for a client login
        $scope = $this->branchScope($request, $request->input('branch') === 'current');
        if ($scope !== null) {
            $profile['company_caid'] = $scope;
            // Staff → his own com_id (same as HR Management) · client / client staff login → the branch itself
            $comId = $request->user() instanceof \App\Models\UserStaff ? ($this->userComIdOrNull($request) ?: $scope) : $scope;
            unset($d['leave_credits']);                          // no leave credits on the branch page
        } else {
            // com_id = the logged-in user's com_id · company = the one picked, default my own company (e.g. MAIN 00000 IGB ACCOUNTING …)
            $comId = $this->userComId($request);
            if (empty($profile['company_caid'])) $profile['company_caid'] = $this->myCompany($request);
            $this->checkCompany($request, $profile['company_caid'] ?? null);
        }

        $e = DB::transaction(function () use ($d, $profile, $me, $comId) {
            $e = new Employee();
            $e->forceFill($this->fkValid('m_employee', $this->notNullSafe('m_employee', array_merge($profile, [
                'is_active' => $profile['is_active'] ?? true,
                'com_id'    => $comId,
            ]))))->save();
            if (!empty($d['shift']['shift_id'])) $this->applyShift($e, $d['shift'], $me);
            if (!empty($d['salary'])) $this->insertSalary($e, $d['salary'] + ['is_default' => true], $me);
            foreach ($d['banks'] ?? [] as $b) $this->putBank($b + ['is_active' => true], $e->id, null, $me);
            foreach ($d['leave_credits'] ?? [] as $c) $this->putCredit($e->id, $c, $me);
            return $e->fresh();
        });

        $message = "{$e->full_name} added.";
        if (!empty($d['photo'])) {
            try {
                $this->storePhoto($e, $d['photo']);
            } catch (\Throwable $x) {
                $message .= ' The photo was not saved: ' . ($x instanceof \Symfony\Component\HttpKernel\Exception\HttpException ? $x->getMessage() : 'S3 upload failed.') . ' Upload it again.';
            }
        }
        return response()->json(['message' => $message, 'employee' => ['id' => $e->id, 'name' => $e->full_name]]);
    }

    /** S3 folder of the employee photos */
    const PHOTO_FOLDER = 'Employee_Profile';

    /* POST /hr/employees/{id}/photo   { photo: "data:image/jpeg;base64,…" } · { photo: null } removes it  →  S3 Employee_Profile/ */
    public function saveEmployeePhoto(Request $request, int $id)
    {
        $this->guardEmployee($request, $id);
        $e = Employee::findOrFail($id);
        $data = $request->input('photo');
        if (!$data) {
            $old = $e->photo_path ?? null;
            if ($old) Storage::disk('s3')->delete($old);
            Employee::query()->whereKey($id)->update(['photo_path' => null]);
            return response()->json(['message' => 'Photo removed.', 'photo_url' => null]);
        }
        $key = $this->storePhoto($e, (string) $data);
        return response()->json(['message' => 'Photo saved.', 'photo_url' => $this->photoUrl($key)]);
    }

    /**
     * every single-column foreign key of $table: a value that doesn't exist in its table
     * (0, empty, or old data like nob_id) → NULL when the column allows it, else the first row of that table
     */
    private function fkValid(string $table, array $row): array
    {
        $cols = collect(Schema::getColumns($table))->keyBy('name');
        foreach (Schema::getForeignKeys($table) as $fk) {
            if (count($fk['columns']) !== 1) continue;
            $col = $fk['columns'][0];
            $ref = $fk['foreign_columns'][0];
            if (!array_key_exists($col, $row)) continue;
            $v = $row[$col];
            if ($v !== null && $v !== '' && DB::table($fk['foreign_table'])->where($ref, $v)->exists()) continue;
            $row[$col] = ($cols[$col]['nullable'] ?? false) ? null : DB::table($fk['foreign_table'])->orderBy($ref)->value($ref);
        }
        return $row;
    }

    /**
     * NOT NULL columns can't take NULL: an empty field gets the column default,
     * or 0 for numbers / '' for text when the column has none (allowance, etc.).
     * Dates without a value are left out. $onlyGiven = true (update): only the fields sent.
     */
    private function notNullSafe(string $table, array $row, bool $onlyGiven = false): array
    {
        foreach (Schema::getColumns($table) as $c) {
            $name = $c['name'];
            if ($c['nullable'] || $c['auto_increment']) continue;
            if ($onlyGiven && !array_key_exists($name, $row)) continue;
            if (array_key_exists($name, $row) && $row[$name] !== null && $row[$name] !== '') continue;
            $type = strtolower($c['type_name']);
            $isNum = str_contains($type, 'int') || in_array($type, ['decimal', 'double', 'float', 'bit'], true);
            if ($c['default'] !== null) {
                if (array_key_exists($name, $row) && $row[$name] === null) unset($row[$name]);
                continue;
            }
            if (in_array($type, ['date', 'datetime', 'timestamp', 'time', 'year'], true)) { unset($row[$name]); continue; }
            if ($isNum) {
                $row[$name] = 0;
            } elseif (!array_key_exists($name, $row) || $row[$name] === null) {
                $row[$name] = '';
            }
        }
        return $row;
    }
    /* PUT /hr/employees/{id}   update the profile */
    public function updateEmployee(Request $request, int $id)
    {
        $this->guardEmployee($request, $id);
        $e = Employee::findOrFail($id);
        $d = $request->validate($this->employeeRules());
        // branch page / client login: the employee stays in this branch
        if (($scope = $this->branchScope($request, $request->input('branch') === 'current')) !== null) $d['company_caid'] = $scope;
        if (array_key_exists('company_caid', $d) && (int) $d['company_caid'] !== (int) $e->company_caid) $this->checkCompany($request, $d['company_caid']);
        $e->update($this->notNullSafe('m_employee', $d, true));
        return response()->json(['message' => "{$e->full_name} updated."]);
    }

    /* ---------- SSS / PhilHealth brackets (HR Settings) ---------- */
    private function bracketModel(string $type): string
    {
        return match ($type) { 'sss' => SssBracket::class, 'phic' => PhicBracket::class, default => abort(404) };
    }

    /* GET /hr/brackets/{type}   type = sss | phic */
    public function brackets(string $type)
    {
        $m = $this->bracketModel($type);
        return response()->json($m::query()->orderBy('range_from')->get());
    }

    /* POST /hr/brackets/{type} · PUT /hr/brackets/{type}/{id} */
    public function saveBracket(Request $request, string $type, ?int $id = null)
    {
        $m = $this->bracketModel($type);
        $common = [
            'bracket' => ['required', 'integer', 'min:1'], 'bracket_code' => ['required', 'string', 'max:20'],
            'range_from' => ['required', 'numeric', 'min:0'], 'range_to' => ['required', 'numeric', 'gte:range_from'],
            'mo_sal_credit' => ['required', 'numeric', 'min:0'], 'is_active' => ['boolean'],
        ];
        $d = $request->validate($common + ($type === 'sss'
            ? ['er' => ['required', 'numeric', 'min:0'], 'ee' => ['required', 'numeric', 'min:0'], 'ec' => ['required', 'numeric', 'min:0']]
            : ['ps' => ['required', 'numeric', 'min:0'], 'es' => ['required', 'numeric', 'min:0'], 'msb' => ['nullable', 'numeric', 'min:0']]));
        $overlap = $m::query()->where('is_active', true)->when($id, fn ($q) => $q->where('id', '!=', $id))
            ->where('range_from', '<=', $d['range_to'])->where('range_to', '>=', $d['range_from'])->value('bracket_code');
        if ($overlap && ($d['is_active'] ?? true)) abort(422, "The range overlaps bracket {$overlap}.");
        $row = $id ? tap($m::findOrFail($id))->update($d) : $m::create($d);
        return response()->json(['message' => "Bracket {$row->bracket_code} saved.", 'bracket' => $row]);
    }

    /* GET /hr/payroll-cutoffs */
    public function payrollCutoffs()
    {
        return response()->json(PayrollCutoff::query()->orderBy('sort_order')->orderBy('id')->get());
    }

    /* POST /hr/payroll-cutoffs · PUT /hr/payroll-cutoffs/{id}
       { code, name, frequency, start_day, end_day (31 = end of month), pay_days_after, sss_share, philhealth_share, pagibig_share (0 | 0.5 | 1), deduct_loans, is_active, sort_order } */
    public function savePayrollCutoff(Request $request, ?int $id = null)
    {
        $d = $request->validate([
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]+$/', Rule::unique('m_payroll_cutoff', 'code')->ignore($id)],
            'name' => ['nullable', 'string', 'max:50'], 'frequency' => ['required', 'in:semi_monthly,monthly'],
            'start_day' => ['required', 'integer', 'between:1,31'], 'end_day' => ['required', 'integer', 'between:1,31'],
            'pay_days_after' => ['required', 'integer', 'between:0,31'],
            'sss_share' => ['required', 'numeric', 'in:0,0.5,1'], 'philhealth_share' => ['required', 'numeric', 'in:0,0.5,1'], 'pagibig_share' => ['required', 'numeric', 'in:0,0.5,1'],
            'deduct_loans' => ['boolean'], 'is_active' => ['boolean'], 'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);
        $d['code'] = strtoupper($d['code']);
        $d['name'] = $d['name'] ?: "{$d['start_day']} – " . ($d['end_day'] >= 31 ? 'end' : $d['end_day']);
        $row = $id ? tap(PayrollCutoff::findOrFail($id))->update($d) : PayrollCutoff::create($d);
        return response()->json(['message' => "Cut-off {$row->name} saved.", 'cutoff' => $row]);
    }

    /**
     * POST /hr/payroll
     *   code?: type your own payroll code (blank = automatic PR-2026-10-A)
     *   from a cut-off: { cutoff_id, month: "2026-10" (the month the period ends), period_from?, period_to?, pay_date?, *_share?, deduct_loans? }
     *   custom dates  : { frequency, period_from, period_to, pay_date, cutoff_no?, deduct_contributions?, deduct_loans? }
     */
    public function createPayroll(Request $request)
    {
        $d = $request->validate([
            'cutoff_id' => ['nullable', 'integer', 'exists:m_payroll_cutoff,id'], 'month' => ['nullable', 'required_with:cutoff_id', 'date_format:Y-m'],
            'frequency' => ['nullable', 'required_without:cutoff_id', 'in:semi_monthly,monthly,weekly'],
            'period_from' => ['nullable', 'required_without:cutoff_id', 'date'], 'period_to' => ['nullable', 'required_without:cutoff_id', 'date'],
            'pay_date' => ['nullable', 'required_without:cutoff_id', 'date'],
            'cutoff_no' => ['nullable', 'integer', 'between:1,5'], 'deduct_contributions' => ['nullable', 'boolean'], 'deduct_loans' => ['nullable', 'boolean'],
            'sss_share' => ['nullable', 'numeric', 'in:0,0.5,1'], 'philhealth_share' => ['nullable', 'numeric', 'in:0,0.5,1'], 'pagibig_share' => ['nullable', 'numeric', 'in:0,0.5,1'],
            'remarks' => ['nullable', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]+$/'],
        ]);
        $cutoff = !empty($d['cutoff_id']) ? PayrollCutoff::findOrFail($d['cutoff_id']) : null;
        if ($cutoff) {
            $p = $cutoff->period($d['month']);
            $d['frequency'] = $cutoff->frequency;
            $d['period_from'] = $d['period_from'] ?? $p['period_from'];
            $d['period_to'] = $d['period_to'] ?? $p['period_to'];
            $d['pay_date'] = $d['pay_date'] ?? $p['pay_date'];
            foreach (['sss_share', 'philhealth_share', 'pagibig_share'] as $k) $d[$k] = $d[$k] ?? $cutoff->{$k};
            $d['deduct_loans'] = $d['deduct_loans'] ?? $cutoff->deduct_loans;
        } else {
            $share = ($d['deduct_contributions'] ?? true) ? 1 : 0;
            foreach (['sss_share', 'philhealth_share', 'pagibig_share'] as $k) $d[$k] = $d[$k] ?? $share;
        }
        if ($d['period_to'] < $d['period_from']) abort(422, 'Period to must be on or after period from.');

        $to = CarbonImmutable::parse($d['period_to']);
        $cut = $cutoff ? ((int) $cutoff->sort_order ?: 1) : (int) ($d['cutoff_no'] ?? ($to->day <= 15 ? 1 : 2));
        // PR-2026-10-A (cut-off code) · PR-2026-10-M (monthly) · PR-2026-10-W1 (weekly)
        $base = 'PR-' . $to->format('Y-m') . '-' . ($cutoff ? $cutoff->code : match ($d['frequency']) {
            'monthly' => 'M',
            'weekly'  => 'W' . $cut,
            default   => chr(64 + $cut),
        });
        // only one live payroll per frequency for the same days
        $active = PayrollRun::query()->where('frequency', $d['frequency'])->where('status', '!=', 'cancelled')
            ->whereDate('period_from', '<=', $d['period_to'])->whereDate('period_to', '>=', $d['period_from'])->first();
        if ($active) abort(422, "Payroll {$active->code} already covers these dates ({$active->status}). Open it, or cancel it first.");
        if (!empty($d['code'])) {
            // the code typed by the user
            $code = strtoupper($d['code']);
            if (PayrollRun::query()->where('code', $code)->exists()) abort(422, "Payroll code {$code} is already used.");
        } else {
            // a cancelled run keeps its code, so the new one gets the next free code: PR-2026-10-A-2, -3, …
            $code = $base;
            for ($n = 2; PayrollRun::query()->where('code', $code)->exists(); $n++) $code = "{$base}-{$n}";
        }

        $run = PayrollRun::create([
            'code' => $code, 'frequency' => $d['frequency'], 'period_from' => $d['period_from'], 'period_to' => $d['period_to'], 'pay_date' => $d['pay_date'],
            'cutoff_no' => min($cut, 255), 'cutoff_id' => $cutoff?->id,
            'sss_share' => $d['sss_share'], 'philhealth_share' => $d['philhealth_share'], 'pagibig_share' => $d['pagibig_share'],
            'deduct_contributions' => ($d['sss_share'] + $d['philhealth_share'] + $d['pagibig_share']) > 0,
            'deduct_loans' => $d['deduct_loans'] ?? true, 'remarks' => $d['remarks'] ?? null,
            'status' => 'draft', 'prepared_by' => $this->me($request),
        ]);
        return response()->json(['message' => "Payroll {$code} created.", 'run' => $run]);
    }

    /* GET /hr/payroll/{id}   the run + every employee line */
    public function payroll(int $id)
    {
        $run = PayrollRun::findOrFail($id);
        return response()->json([
            // 'run' => $run, 'items' => PayrollItem::query()->with('employee:id,last_name,first_name,middle_name')->where('payroll_run_id', $id)->get(),
            // draft / computed: active employees only · approved / released: everyone who was paid
            // company_caid: for the "Company" filter on the payroll list
            'run' => $run, 'items' => PayrollItem::query()->with('employee:id,last_name,first_name,middle_name,company_caid')->where('payroll_run_id', $id)
                ->when(in_array($run->status, ['draft', 'computed'], true), fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('is_active', 1)))->get(),
            'exclusions' => PayrollExclusion::query()->where('payroll_run_id', $id)->get()->keyBy('employee_id'),
        ]);
    }

    /* GET /hr/payroll/items/{id}   one payslip */
    public function payslip(int $id)
    {
        $item = PayrollItem::with('run', 'employee:id,last_name,first_name,middle_name,sss_no,phic_no,hdmf_no,tin', 'lines')->findOrFail($id);
        // not approved yet: recompute this employee first, so the payslip always matches the attendance, OT, leave and loans of today
        if (in_array($item->run->status, ['draft', 'computed'], true)) {
            $run = $item->run;
            $empId = $item->employee_id;
            $this->attempt(fn () => $this->payrollCalc->compute($run, [$empId]));
            $item = PayrollItem::with('run', 'employee:id,last_name,first_name,middle_name,sss_no,phic_no,hdmf_no,tin', 'lines')
                ->where('payroll_run_id', $run->id)->where('employee_id', $empId)->firstOrFail();
        }
        // loans due this cut-off (one checkbox each on the payslip), including the ones skipped
        $dues = [];
        if ($item->run->deduct_loans) {
            foreach ($this->lending->payrollDues($item->employee_id, CarbonImmutable::parse($item->run->period_to)->toDateString(), $item->run->pay_date) as $due) {
                $dues[] = ['loan_id' => $due['loan']->id, 'reference_no' => $due['loan']->reference_no, 'amount' => $due['amount']];
            }
            // already posted (approved): show the deducted loans from the lines
            if (!$dues) {
                foreach ($item->lines->where('reference_type', 'lending_loan') as $l) {
                    $dues[] = ['loan_id' => $l->reference_id, 'reference_no' => trim(str_replace('Loan', '', $l->description)), 'amount' => (float) $l->amount];
                }
            }
        }
        // employee share of each benefit in this payroll (whole month × the cut-off share), shown on the switches even when skipped
        $c = $this->payrollCalc->contributions((float) $item->monthly_rate, CarbonImmutable::parse($item->run->period_to)->toDateString(), (float) $item->gross_pay);
        $amounts = [];
        foreach (['sss_share' => 'SSS', 'philhealth_share' => 'PHILHEALTH', 'pagibig_share' => 'PAGIBIG'] as $key => $type) {
            $amounts[$key] = round((float) ($c[$type]['ee'] ?? 0) * $item->run->shareOf($type), 2);
        }
        // PO and insurance of this payroll (one checkbox each on the payslip), including the ones skipped
        $poDues = $this->payrollCalc->poDues($item->run, $item->employee_id);
        $insDues = $this->payrollCalc->insuranceDues($item->run, $item->employee_id);
        return response()->json($item->toArray() + ['loan_dues' => $dues, 'benefit_amounts' => $amounts, 'po_dues' => $poDues, 'insurance_dues' => $insDues]);
    }

    /* POST /hr/payroll/{id}/compute   { employee_ids? } */
    public function computePayroll(Request $request, int $id)
    {
        $d = $request->validate(['employee_ids' => ['nullable', 'array'], 'employee_ids.*' => ['integer']]);
        // $run = $this->attempt(fn () => $this->payrollCalc->compute(PayrollRun::findOrFail($id), $d['employee_ids'] ?? null));
        // active employees only: inactive ones are taken out of the payroll before computing
        $run = PayrollRun::findOrFail($id);
        $active = Employee::query()->where('is_active', 1)->pluck('id')->map(fn ($v) => (int) $v)->all();
        $ids = isset($d['employee_ids']) ? array_values(array_intersect(array_map('intval', $d['employee_ids']), $active)) : $active;
        if (in_array($run->status, ['draft', 'computed'], true)) {
            PayrollItem::query()->where('payroll_run_id', $run->id)->whereNotIn('employee_id', $active ?: [0])->get()->each->delete();
        }
        $run = $this->attempt(fn () => $this->payrollCalc->compute($run, $ids));
        return response()->json(['message' => 'Payroll computed.', 'run' => $run]);
    }

    /* POST /hr/payroll/{id}/approve   posts loan deductions, locks attendance */
    public function approvePayroll(Request $request, int $id)
    {
        [$by, $via, $sup] = $this->supervisorApproval($request);
        $run = $this->attempt(fn () => $this->payrollCalc->approve(PayrollRun::findOrFail($id), $by));
        $run->update(['approved_via' => $via, 'approval_requested_by' => $this->me($request),
            'remarks' => trim(($run->remarks ? $run->remarks . ' · ' : '') . "Approved by {$sup->username}")]);
        return response()->json(['message' => "Payroll approved by {$sup->username}.", 'run' => $run->fresh()]);
    }

    /* POST /hr/payroll/{id}/release */
    public function releasePayroll(Request $request, int $id)
    {
        $run = PayrollRun::findOrFail($id);
        if ($run->status !== 'approved') abort(422, 'Approve the payroll first.');
        $run->update(['status' => 'released', 'released_at' => $this->now()]);
        return response()->json(['message' => 'Payroll released.']);
    }

    /* POST /hr/payroll/{id}/undo-release   released → approved */
    public function undoReleasePayroll(Request $request, int $id)
    {
        $this->supervisorApproval($request);
        $run = PayrollRun::findOrFail($id);
        if ($run->status !== 'released') abort(422, 'Only a released payroll can be undone.');
        $run->update(['status' => 'approved', 'released_at' => null]);
        return response()->json(['message' => "Release of {$run->code} undone. It is approved again."]);
    }

    /* POST /hr/payroll/{id}/undo-approve   approved → computed (loan payments removed, attendance unlocked) */
    public function undoApprovePayroll(Request $request, int $id)
    {
        $this->supervisorApproval($request);
        $run = $this->attempt(fn () => $this->payrollCalc->undoApprove(PayrollRun::findOrFail($id)));
        return response()->json(['message' => "Approval of {$run->code} undone. You can recompute it now.", 'run' => $run]);
    }

    /* DELETE /hr/payroll/{id}   only draft / computed */
    public function cancelPayroll(Request $request, int $id)
    {
        [, , $sup] = $this->supervisorApproval($request); // supervisor override, same as approve
        $run = PayrollRun::findOrFail($id);
        if (!in_array($run->status, ['draft', 'computed'], true)) abort(422, 'An approved payroll cannot be cancelled.');
        DB::transaction(function () use ($run, $sup) {
            $run->items()->delete();
            $run->update(['status' => 'cancelled', 'remarks' => trim(($run->remarks ? $run->remarks . ' · ' : '') . "Cancelled by {$sup->username}")]);
        });
        return response()->json(['message' => "Payroll {$run->code} cancelled by {$sup->username}."]);
    }

    /* =====================================================================
       LENDING
       ===================================================================== */

    /* GET /lending/summary   the fund at a glance */
    public function lendingSummary()
    {
        $invested = (float) LendingInvestment::query()->where('status', 'active')->sum('principal_balance');
        $interestOwed = (float) LendingInvestment::query()->where('status', 'active')->sum('interest_balance');
        $outstanding = (float) LendingLoan::query()->where('status', 'released')->sum('balance');
        $released = (float) LendingLoan::query()->whereIn('status', ['released', 'paid'])->sum('principal');
        $collected = (float) LendingLoan::query()->whereIn('status', ['released', 'paid'])->sum('total_paid');
        $cashedOut = (float) LendingInvestment::query()->sum('total_cashed_out');
        $deposits = (float) LendingInvestment::query()->sum('total_invested');
        return response()->json([
            'active_investments' => round($invested, 2),
            'interest_owed_to_investors' => round($interestOwed, 2),
            'loans_outstanding' => round($outstanding, 2),
            'loan_interest_earned' => round((float) LendingLoan::query()->whereIn('status', ['released', 'paid'])->sum('total_interest'), 2),
            'cash_on_hand' => round($deposits - $cashedOut - $released + $collected, 2),
        ]);
    }

    /* GET /lending/dashboard   the IGBLending Excel dashboard
       capital        = total investment + net profit
       cash balance   = total investment + total collected − total lent − withdrawal
       total lent     = principal of every released / paid loan
       collected      = every payment received · net profit = interest collected (amount − principal; a penalty counts as interest)
       receivable     = dues not paid yet (amount · outstanding principal · future interest)
       overdue        = unpaid dues before today · due today = unpaid dues of today */
    public function lendingDashboard()
    {
        $today = LendingCalculator::today();
        $live = ['released', 'paid'];

        $invested = (float) LendingInvestment::query()->sum('total_invested');
        $withdrawn = (float) LendingInvestment::query()->sum('total_cashed_out');
        // $lent = (float) LendingLoan::query()->whereIn('status', $live)->sum('principal');
        // total lent = principal of the dues (same as the Excel dashboard: Σ Monthly Principal of RepaymentSchedule)
        //   a released loan without dues yet → its principal
        $lent = (float) DB::table('t_lending_loan_schedule as S')->join('t_lending_loan as L', 'L.id', '=', 'S.loan_id')
                ->whereIn('L.status', $live)->sum('S.principal_due')
            + (float) LendingLoan::query()->whereIn('status', $live)
                ->whereNotExists(fn ($q) => $q->from('t_lending_loan_schedule as S2')->whereColumn('S2.loan_id', 't_lending_loan.id'))->sum('principal');

        $dues = DB::table('t_lending_loan_schedule as S')->join('t_lending_loan as L', 'L.id', '=', 'S.loan_id')->whereIn('L.status', $live);
        $paid = (clone $dues)->where('S.status', 'paid')
            ->selectRaw('COALESCE(SUM(S.amount_due),0) AS amount, COALESCE(SUM(S.principal_due),0) AS principal, COALESCE(SUM(S.interest_due),0) AS interest')->first();
        $open = (clone $dues)->where('S.status', '<>', 'paid')
            ->selectRaw('COALESCE(SUM(S.amount_due - S.amount_paid),0) AS amount,
                COALESCE(SUM(S.principal_due - GREATEST(0, S.amount_paid - S.interest_due)),0) AS principal,
                COALESCE(SUM(GREATEST(0, S.interest_due - S.amount_paid)),0) AS interest')->first();
            // a partly paid due: what was paid comes off its interest first, then its principal
            //   → Outstanding Principal + Future Interest = Total Receivable

        $base = fn () => DB::table('t_lending_loan_schedule as S')->join('t_lending_loan as L', 'L.id', '=', 'S.loan_id');

        // cash received = every payment recorded (manual + payroll, partial ones too), not only the dues fully paid
        $pay = DB::table('t_lending_loan_payment as P')->join('t_lending_loan as L', 'L.id', '=', 'P.loan_id')->whereIn('L.status', $live)
            ->selectRaw('COALESCE(SUM(P.amount),0) AS amount, COALESCE(SUM(P.principal_paid),0) AS principal, COALESCE(SUM(P.amount - P.principal_paid),0) AS interest')->first();
        $received = (float) $pay->amount;

        $r = fn ($v) => round((float) $v, 2);
        return response()->json([
            'as_of'               => $today,
            'capital'             => $r($invested + $pay->interest),
            'total_investment'    => $r($invested),
            // 'cash_balance'        => $r($invested + $paid->amount - $lent - $withdrawn),
            'cash_balance'        => $r($invested + $received - $lent - $withdrawn),
            'withdrawal'          => $r($withdrawn),
            'total_lent'          => $r($lent),
            // 'total_collected'     => $r($paid->amount),
            // 'collected_principal' => $r($paid->principal),
            'total_collected'     => $r($received),          // every payment received (t_lending_loan_payment), not amount_due
            'collected_principal' => $r($pay->principal),
            'net_profit'          => $r($pay->interest),           // interest COLLECTED (partial payments too) = Collection / Ledger 4000
            'total_receivable'    => $r($open->amount),
            'outstanding_principal' => $r($open->principal),
            'future_interest'     => $r($open->interest),
            'overdue_count'       => $base()->where('S.status', '<>', 'paid')->where('L.status', 'released')->where('S.due_date', '<', $today)->count(),
            'due_today_count'     => $base()->where('S.status', '<>', 'paid')->where('L.status', 'released')->where('S.due_date', $today)->count(),
        ]);
    }

    /* GET /lending/dashboard/detail/{key}   what makes up one amount of the Lending dashboard (same filters as lendingDashboard)
       → { title, as_of, formula: [{label, key, amount, op}], columns: [{key, label, type}], rows: [...], total, total_key } */
    const LENDING_LIVE = ['released', 'paid'];

    public function lendingDashboardDetail(string $key)
    {
        $r = fn ($v) => round((float) $v, 2);
        $f = $this->dashFigures();
        $inv = fn () => DB::table('t_lending_investment as I')->leftJoin('m_lending_member as M', 'M.id', '=', 'I.member_id');
        $loan = fn () => DB::table('t_lending_loan as L')->leftJoin('m_lending_member as M', 'M.id', '=', 'L.member_id')->whereIn('L.status', self::LENDING_LIVE);
        $sched = '(SELECT loan_id, COUNT(*) n, SUM(principal_due) principal, SUM(interest_due) interest, SUM(amount_due - amount_paid) open_amount,
                    SUM(amount_due) amount, MIN(due_date) next_due,
                    SUM(principal_due - GREATEST(0, amount_paid - interest_due)) open_principal, SUM(GREATEST(0, interest_due - amount_paid)) open_interest
                    FROM t_lending_loan_schedule WHERE status %s GROUP BY loan_id) AS X';
        $invCols = [['reference_no', 'Ref #'], ['name', 'Investor'], ['date_invested', 'Date invested', 'date']];
        $loanCols = [['reference_no', 'Loan #'], ['name', 'Borrower'], ['date_released', 'Released', 'date']];

        switch ($key) {
            case 'capital':
                $title = 'Capital';
                $formula = [['Total Investment', 'total_investment', $f['invested'], '+'], ['Net Profit (interest collected)', 'net_profit', $f['profit'], '+']];
                [$cols, $rows, $sum] = [[...$invCols, ['total_invested', 'Invested', 'money'], ['status', 'Status']],
                    $inv()->orderByDesc('I.total_invested')->get(['I.reference_no', 'M.name', 'I.date_invested', 'I.total_invested', 'I.status']), 'total_invested'];
                break;
            case 'total_investment':
                $title = 'Total Investment';
                $formula = [];
                [$cols, $rows, $sum] = [[...$invCols, ['total_invested', 'Invested', 'money'], ['status', 'Status']],
                    $inv()->orderByDesc('I.total_invested')->get(['I.reference_no', 'M.name', 'I.date_invested', 'I.total_invested', 'I.status']), 'total_invested'];
                break;
            case 'withdrawal':
                $title = 'Withdrawal';
                $formula = [];
                [$cols, $rows, $sum] = [[...$invCols, ['total_invested', 'Invested', 'money'], ['total_cashed_out', 'Cashed out', 'money']],
                    $inv()->where('I.total_cashed_out', '>', 0)->orderByDesc('I.total_cashed_out')->get(['I.reference_no', 'M.name', 'I.date_invested', 'I.total_invested', 'I.total_cashed_out']), 'total_cashed_out'];
                break;
            case 'cash_balance':
                $title = 'Cash Balance';
                $formula = [['Total Investment', 'total_investment', $f['invested'], '+'], ['Total Collected (every payment received)', 'total_collected', $f['received'], '+'],
                            ['Total Lent', 'total_lent', $f['lent'], '−'], ['Withdrawal', 'withdrawal', $f['withdrawn'], '−']];
                [$cols, $rows, $sum] = [[], collect(), null];
                break;
            case 'total_lent':
                $title = 'Total Lent';
                $formula = [];
                $rows = $loan()->leftJoin(DB::raw(sprintf($sched, "IS NOT NULL")), 'X.loan_id', '=', 'L.id')
                    ->selectRaw('L.reference_no, M.name, L.date_released, COALESCE(X.n, 0) AS dues, COALESCE(X.principal, L.principal) AS lent, L.status')
                    ->orderByDesc('lent')->get();
                $cols = [...$loanCols, ['dues', 'Dues', 'int'], ['lent', 'Lent (principal)', 'money'], ['status', 'Status']];
                $sum = 'lent';
                break;
            case 'total_collected':
            case 'collected_principal':
                $title = $key === 'total_collected' ? 'Total Collected' : 'Collected Principal';
                $formula = $key === 'total_collected' ? [] : [['Total Collected', 'total_collected', $f['received'], '+'], ['Interest collected', null, $f['received'] - $f['received_principal'], '−']];
                $rows = DB::table('t_lending_loan_payment as P')->join('t_lending_loan as L', 'L.id', '=', 'P.loan_id')->leftJoin('m_lending_member as M', 'M.id', '=', 'L.member_id')
                    ->whereIn('L.status', self::LENDING_LIVE)->groupBy('L.id', 'L.reference_no', 'M.name', 'L.date_released')
                    ->selectRaw('L.reference_no, M.name, L.date_released, COUNT(*) AS payments, MAX(P.payment_date) AS last_paid,
                                 SUM(P.amount) AS amount, SUM(P.principal_paid) AS principal,
                                 SUM(P.amount) - SUM(P.principal_paid) AS interest')
                    ->orderByDesc($key === 'total_collected' ? 'amount' : 'principal')->get();
                $cols = [...$loanCols, ['payments', 'Payments', 'int'], ['last_paid', 'Last paid', 'date'], ['amount', 'Collected', 'money'], ['principal', 'Principal', 'money'], ['interest', 'Interest', 'money']]; // , ['penalty', 'Penalty', 'money'] (no penalty income)
                $sum = $key === 'total_collected' ? 'amount' : 'principal';
                break;
            case 'net_profit':
                $title = 'Net Profit';
                $formula = [];
                // interest COLLECTED per loan, from the payments (partial ones too) · same as Collection and Ledger 4000
                $rows = DB::table('t_lending_loan_payment as P')->join('t_lending_loan as L', 'L.id', '=', 'P.loan_id')->leftJoin('m_lending_member as M', 'M.id', '=', 'L.member_id')
                    ->whereIn('L.status', self::LENDING_LIVE)->groupBy('L.id', 'L.reference_no', 'M.name', 'L.date_released')
                    ->selectRaw('L.reference_no, M.name, L.date_released, COUNT(*) AS payments, SUM(P.amount) AS amount,
                                 SUM(P.amount - P.principal_paid) AS interest')
                    ->orderByDesc('interest')->get();
                $cols = [...$loanCols, ['payments', 'Payments', 'int'], ['amount', 'Collected', 'money'], ['interest', 'Interest (profit)', 'money']];
                $sum = 'interest';
                break;
            case 'total_receivable':
            case 'outstanding_principal':
            case 'future_interest':
                $title = ['total_receivable' => 'Total Receivable', 'outstanding_principal' => 'Outstanding Principal', 'future_interest' => 'Future Interest'][$key];
                $formula = $key === 'total_receivable' ? [['Outstanding Principal', 'outstanding_principal', $f['open_principal'], '+'], ['Future Interest', 'future_interest', $f['open_interest'], '+'],
                    ] : [];
                $rows = $loan()->join(DB::raw(sprintf($sched, "<> 'paid'")), 'X.loan_id', '=', 'L.id')
                    ->selectRaw('L.reference_no, M.name, L.date_released, X.n AS dues, X.next_due, X.open_amount AS amount, X.open_principal AS principal, X.open_interest AS interest')
                    ->orderByDesc($key === 'total_receivable' ? 'X.open_amount' : ($key === 'outstanding_principal' ? 'X.open_principal' : 'X.open_interest'))->get();
                $cols = [...$loanCols, ['dues', 'Unpaid dues', 'int'], ['next_due', 'Next due', 'date'], ['amount', 'Receivable', 'money'], ['principal', 'Principal', 'money'], ['interest', 'Interest', 'money']];
                $sum = ['total_receivable' => 'amount', 'outstanding_principal' => 'principal', 'future_interest' => 'interest'][$key];
                // receivable by the YEAR the dues fall due (2026 receivable, 2027 receivable, …) · same open principal / interest as above
                $years = DB::table('t_lending_loan_schedule as S')->join('t_lending_loan as L', 'L.id', '=', 'S.loan_id')
                    ->whereIn('L.status', self::LENDING_LIVE)->where('S.status', '<>', 'paid')
                    ->groupByRaw('YEAR(S.due_date)')->orderByRaw('YEAR(S.due_date)')
                    ->selectRaw('YEAR(S.due_date) AS year, COUNT(*) AS dues,
                                 SUM(S.principal_due - GREATEST(0, S.amount_paid - S.interest_due)) AS principal,
                                 SUM(GREATEST(0, S.interest_due - S.amount_paid)) AS interest')->get()
                    ->map(fn ($y) => ['year' => (int) $y->year, 'dues' => (int) $y->dues, 'principal' => $r($y->principal), 'interest' => $r($y->interest),
                        'total' => $r((float) $y->principal + (float) $y->interest)])->values()->all();
                break;
            default:
                // receivable_2027 → the unpaid dues that fall due in that year (from the year cards of Total Receivable)
                if (!preg_match('/^receivable_(\d{4})$/', $key, $mm)) abort(404, 'Unknown dashboard amount.');
                $yr = (int) $mm[1];
                $title = "{$yr} Receivable";
                $open = fn () => DB::table('t_lending_loan_schedule as S')->join('t_lending_loan as L', 'L.id', '=', 'S.loan_id')
                    ->whereIn('L.status', self::LENDING_LIVE)->where('S.status', '<>', 'paid')->whereYear('S.due_date', $yr);
                $P = 'S.principal_due - GREATEST(0, S.amount_paid - S.interest_due)';
                $I = 'GREATEST(0, S.interest_due - S.amount_paid)';
                // per BORROWER: every borrower with dues in that year, their loans, principal + interest
                $tot = $open()->selectRaw("COALESCE(SUM({$P}),0) AS p, COALESCE(SUM({$I}),0) AS i")->first();
                $formula = [['Principal', null, (float) $tot->p, '+'], ['Interest', null, (float) $tot->i, '+']];
                $rows = $open()->leftJoin('m_lending_member as M', 'M.id', '=', 'L.member_id')
                    ->groupBy('L.member_id', 'M.code', 'M.name')
                    ->selectRaw("M.code AS reference_no, M.name, COUNT(DISTINCT L.id) AS loans,
                                 GROUP_CONCAT(DISTINCT L.reference_no ORDER BY L.reference_no SEPARATOR ', ') AS loan_nos,
                                 COUNT(*) AS dues, MIN(S.due_date) AS first_due, MAX(S.due_date) AS last_due,
                                 SUM({$P}) + SUM({$I}) AS amount, SUM({$P}) AS principal, SUM({$I}) AS interest")
                    ->orderBy('M.name')->get();
                $cols = [['reference_no', 'Member #'], ['name', 'Borrower'], ['loans', 'Loans', 'int'], ['loan_nos', 'Loan #'],
                    ['dues', "Dues in {$yr}", 'int'], ['first_due', 'First due', 'date'], ['last_due', 'Last due', 'date'],
                    ['amount', 'Receivable', 'money'], ['principal', 'Principal', 'money'], ['interest', 'Interest', 'money']];
                $sum = 'amount';
        }

        $rows = collect($rows)->map(fn ($x) => (array) $x)->values();
        return response()->json([
            'title' => $title, 'as_of' => LendingCalculator::today(),
            'formula' => array_map(fn ($x) => ['label' => $x[0], 'key' => $x[1], 'amount' => $r($x[2]), 'op' => $x[3]], $formula),
            'columns' => array_map(fn ($c) => ['key' => $c[0], 'label' => $c[1], 'type' => $c[2] ?? 'text'], $cols),
            'rows' => $rows,
            'total' => $sum ? $r($rows->sum(fn ($x) => (float) ($x[$sum] ?? 0))) : null,
            'total_key' => $sum,
            'years' => $years ?? [],
        ]);
    }

    /** the dashboard figures (same as lendingDashboard) */
    private function dashFigures(): array
    {
        $live = self::LENDING_LIVE;
        $invested = (float) DB::table('t_lending_investment')->sum('total_invested');
        $withdrawn = (float) DB::table('t_lending_investment')->sum('total_cashed_out');
        $lent = (float) DB::table('t_lending_loan_schedule as S')->join('t_lending_loan as L', 'L.id', '=', 'S.loan_id')->whereIn('L.status', $live)->sum('S.principal_due')
            + (float) DB::table('t_lending_loan')->whereIn('status', $live)
                ->whereNotExists(fn ($q) => $q->from('t_lending_loan_schedule as S2')->whereColumn('S2.loan_id', 't_lending_loan.id'))->sum('principal');
        $dues = DB::table('t_lending_loan_schedule as S')->join('t_lending_loan as L', 'L.id', '=', 'S.loan_id')->whereIn('L.status', $live);
        $paid = (clone $dues)->where('S.status', 'paid')->selectRaw('COALESCE(SUM(S.interest_due),0) AS interest')->first();
        $open = (clone $dues)->where('S.status', '<>', 'paid')
            ->selectRaw('COALESCE(SUM(S.amount_due - S.amount_paid),0) AS amount,
                COALESCE(SUM(S.principal_due - GREATEST(0, S.amount_paid - S.interest_due)),0) AS principal,
                COALESCE(SUM(GREATEST(0, S.interest_due - S.amount_paid)),0) AS interest')->first();
            // a partly paid due: what was paid comes off its interest first, then its principal
            //   → Outstanding Principal + Future Interest = Total Receivable
        $pay = DB::table('t_lending_loan_payment as P')->join('t_lending_loan as L', 'L.id', '=', 'P.loan_id')->whereIn('L.status', $live)
            ->selectRaw('COALESCE(SUM(P.amount),0) AS amount, COALESCE(SUM(P.principal_paid),0) AS principal, COALESCE(SUM(P.amount - P.principal_paid),0) AS interest')->first();
        return [
            // net profit = interest COLLECTED (every payment, partial too) · same as Collection and Ledger 4000 · a penalty counts as interest
            'invested' => $invested, 'withdrawn' => $withdrawn, 'lent' => $lent, 'profit' => (float) $pay->interest,
            'received' => (float) $pay->amount, 'received_principal' => (float) $pay->principal,
            'open_amount' => (float) $open->amount, 'open_principal' => (float) $open->principal, 'open_interest' => (float) $open->interest,
        ];
    }

    /* POST /lending/settings   PUT /lending/settings/{id} */
    public function saveLendingSetting(Request $request, ?int $id = null)
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:100'], 'applies_to' => ['required', 'in:loan,investment'],
            // flat = the IGBLending Excel rule: the rate is per due, on the original amount (loans only)
            'interest_type' => ['required', 'in:per_day,per_month,fixed,flat'], 'interest_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'fixed_interest' => ['nullable', 'numeric', 'min:0'], 'min_amount' => ['nullable', 'numeric', 'min:0'],
            'max_amount' => ['nullable', 'numeric', 'min:0'], 'max_term_months' => ['nullable', 'integer', 'min:1', 'max:120'],
            'penalty_rate_per_day' => ['nullable', 'numeric', 'min:0', 'max:1'], 'lock_in_days' => ['nullable', 'integer', 'min:0'],
            'payroll_deductible' => ['boolean'], 'is_default' => ['boolean'], 'is_active' => ['boolean'],
        ]);
        $row = DB::transaction(function () use ($d, $id, $request) {
            if (!empty($d['is_default'])) LendingSetting::query()->where('applies_to', $d['applies_to'])->update(['is_default' => false]);
            return $id ? tap(LendingSetting::findOrFail($id))->update($d) : LendingSetting::create($d + ['created_by' => $this->me($request)]);
        });
        return response()->json(['message' => 'Lending setting saved.', 'setting' => $row]);
    }

    /* GET /lending/members   POST /lending/members   { employee_id } or { name, contact_no, … } */
    public function members()
    {
        $members = LendingMember::query()->withSum(['investments as invested' => fn ($q) => $q->where('status', 'active')], 'principal_balance')
            ->withSum(['loans as loan_balance' => fn ($q) => $q->where('status', 'released')], 'balance')->get();
        // active employees who are not members yet can be picked too (they become members on their first investment / loan)
        $taken = $members->pluck('employee_id')->filter()->values()->all();
        $employees = Employee::query()->where('is_active', 1)->whereNotIn('id', $taken ?: [0])
            ->orderBy('last_name')->orderBy('first_name')->get(['id', 'last_name', 'first_name', 'middle_name', 'suffix']);
        $rows = $members->map(fn (LendingMember $m) => $m->toArray() + ['key' => "m{$m->id}", 'is_member' => true])
            ->concat($employees->map(fn (Employee $e) => [
                'key' => "e{$e->id}", 'id' => null, 'is_member' => false, 'member_type' => 'employee', 'employee_id' => $e->id,
                'name' => $e->full_name, 'is_active' => true, 'invested' => null, 'loan_balance' => null,
            ]))
            ->sortBy(fn ($r) => mb_strtolower((string) $r['name']))->values();
        return response()->json($rows);
    }

    /** the investor / borrower: { member_id } or { employee_id } (an employee becomes a member on first use) */
    private function memberFrom(Request $request): LendingMember
    {
        $d = $request->validate([
            'member_id' => ['nullable', 'required_without:employee_id', 'integer', 'exists:m_lending_member,id'],
            'employee_id' => ['nullable', 'integer', 'exists:m_employee,id'],
        ]);
        if (!empty($d['member_id'])) return LendingMember::findOrFail($d['member_id']);
        $e = Employee::findOrFail($d['employee_id']);
        return LendingMember::firstOrCreate(['employee_id' => $e->id], [
            'member_type' => 'employee', 'name' => $e->full_name, 'is_active' => true, 'created_by' => $this->me($request),
        ]);
    }

    public function saveMember(Request $request, ?int $id = null)
    {
        $d = $request->validate([
            'member_type' => ['required', 'in:employee,outside'],
            'code' => ['nullable', 'string', 'max:10', Rule::unique('m_lending_member', 'code')->ignore($id)],
            'employee_id' => ['nullable', 'required_if:member_type,employee', 'integer', 'exists:m_employee,id', Rule::unique('m_lending_member', 'employee_id')->ignore($id)],
            'name' => ['nullable', 'required_if:member_type,outside', 'string', 'max:150'],
            'contact_no' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:150'], 'address' => ['nullable', 'string', 'max:255'],
            'bank_name' => ['nullable', 'string', 'max:100'], 'account_no' => ['nullable', 'string', 'max:50'], 'is_active' => ['boolean'],
        ]);
        if ($d['member_type'] === 'employee') {
            $d['name'] = Employee::findOrFail($d['employee_id'])->full_name;
        } else {
            $d['employee_id'] = null;
        }
        $row = $id ? tap(LendingMember::findOrFail($id))->update($d) : LendingMember::create($d + ['created_by' => $this->me($request)]);
        return response()->json(['message' => 'Member saved.', 'member' => $row]);
    }

    /* GET /lending/investments?status= */
    public function investments(Request $request)
    {
        $today = LendingCalculator::today();
        $query = LendingInvestment::query()->with('member:id,code,name,member_type')
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when(trim((string) $request->query('q')), fn ($q, $v) => $q->where(fn ($w) => $w->where('reference_no', 'like', "%{$v}%")
                ->orWhereHas('member', fn ($m) => $m->where('name', 'like', "%{$v}%")->orWhere('code', 'like', "%{$v}%"))));

        // ?sort=&dir=asc|desc  (only these columns)
        $sorts = ['reference_no' => 'reference_no', 'date_invested' => 'date_invested', 'interest' => 'interest_rate',
            'principal_balance' => 'principal_balance', 'status' => 'status'];
        $dir = strtolower((string) $request->query('dir')) === 'asc' ? 'asc' : 'desc';
        $sort = (string) $request->query('sort', '');
        if ($sort === 'member') {
            $query->orderBy(LendingMember::query()->select('name')->whereColumn('m_lending_member.id', 't_lending_investment.member_id'), $dir);
        } elseif (isset($sorts[$sort])) {
            $query->orderBy($sorts[$sort], $dir);
        }
        $query->orderByDesc('date_invested')->orderByDesc('id');
        $row = fn (LendingInvestment $inv) => $inv->toArray() + [
            'today' => $inv->status === 'active' ? $this->lending->preview($inv, $today) : null,
        ];

        // ?page= → only that page is read from the database · totals = ALL the investments of the filter (not only the page)
        if ($request->filled('page')) {
            $all = (clone $query)->get()->map($row);
            $totals = [
                'invested' => round((float) $all->sum('principal_balance'), 2),
                'earned'   => round((float) $all->sum(fn ($r) => $r['today'] ? $r['today']['interest_earned'] : $r['total_interest_earned']), 2),
                'value'    => round((float) $all->sum(fn ($r) => $r['today']['cashout_value'] ?? 0), 2),
            ];
            return response()->json($this->pageOf($request, $query, $row) + ['totals' => $totals]);
        }
        return response()->json($query->get()->map($row));
    }

    /* GET /lending/investments/{id}?as_of=   statement + "if cashed out on" value */
    public function investment(Request $request, int $id)
    {
        $inv = LendingInvestment::with('member', 'transactions')->findOrFail($id);
        return response()->json(['investment' => $inv, 'preview' => $this->lending->preview($inv, $request->query('as_of'))]);
    }

    /* POST /lending/investments   { member_id, amount, date_invested, lending_setting_id?, interest_type?, interest_rate?, fixed_interest?, lock_in_days? } */
    public function invest(Request $request)
    {
        $d = $request->validate([
            'amount' => ['required', 'numeric', 'min:1'],
            'date_invested' => ['nullable', 'date'], 'lending_setting_id' => ['nullable', 'integer', 'exists:m_lending_setting,id'],
            'interest_type' => ['nullable', 'in:per_day,per_month,fixed'], 'interest_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'fixed_interest' => ['nullable', 'numeric', 'min:0'], 'lock_in_days' => ['nullable', 'integer', 'min:0'],
        ]);
        $setting = !empty($d['lending_setting_id']) ? LendingSetting::find($d['lending_setting_id']) : null;
        $member = $this->memberFrom($request);
        $inv = $this->attempt(fn () => $this->lending->invest($member, (float) $d['amount'],
            $d['date_invested'] ?? LendingCalculator::today(), $setting,
            array_filter(array_intersect_key($d, array_flip(['interest_type', 'interest_rate', 'fixed_interest', 'lock_in_days'])), fn ($v) => $v !== null),
            $this->me($request)));
        return response()->json(['message' => "Investment {$inv->reference_no} saved.", 'investment' => $inv]);
    }

    /* POST /lending/investments/{id}/top-up   { amount, date } */
    public function topUp(Request $request, int $id)
    {
        $d = $request->validate(['amount' => ['required', 'numeric', 'min:1'], 'date' => ['nullable', 'date']]);
        $inv = $this->attempt(fn () => $this->lending->topUp(LendingInvestment::findOrFail($id), (float) $d['amount'], $d['date'] ?? LendingCalculator::today(), $this->me($request)));
        return response()->json(['message' => 'Top-up saved.', 'investment' => $inv]);
    }

    /* POST /lending/investments/{id}/cashout   { amount (empty = all), date } */
    public function cashout(Request $request, int $id)
    {
        $d = $request->validate(['amount' => ['nullable', 'numeric', 'min:0.01'], 'date' => ['nullable', 'date']]);
        $res = $this->attempt(fn () => $this->lending->cashout(LendingInvestment::findOrFail($id), isset($d['amount']) ? (float) $d['amount'] : null,
            $d['date'] ?? LendingCalculator::today(), $this->me($request)));
        return response()->json(['message' => 'Cash-out of ' . number_format($res['paid'], 2) . ' saved.'] + $res);
    }

    /* ================= PROFIT SHARE (the IGBLending capital-share sheet) =================
       capital share %  = investor's capital ÷ total capital (all investments)
       profit share     = capital share % × net profit (interest of the paid loan dues)
       months           = full months invested, in half months (8, 8.5, 9 …), counted per deposit / top-up, at most the period
       interest earned  = profit share × months ÷ period months          (what is not earned stays with management)
       cash-out         = capital + interest earned − interest already credited */
    private function profitShare(LendingInvestment $inv, string $asOf, float $period): array
    {
        $period = max(1, $period);
        $totalCapital = (float) LendingInvestment::query()->sum('total_invested');
        $profit = (float) DB::table('t_lending_loan_schedule as S')->join('t_lending_loan as L', 'L.id', '=', 'S.loan_id')
            ->whereIn('L.status', ['released', 'paid'])->where('S.status', 'paid')->sum('S.interest_due');
        $end = CarbonImmutable::parse($asOf)->startOfDay();

        $rows = [];
        $weighted = 0.0;
        $deposits = DB::table('t_lending_investment_txn')->where('investment_id', $inv->id)
            ->whereIn('txn_type', ['deposit', 'top_up'])->orderBy('txn_date')->orderBy('id')->get(['txn_date', 'amount']);
        foreach ($deposits as $t) {
            $from = CarbonImmutable::parse($t->txn_date)->startOfDay();
            $months = 0.0;
            if ($end->greaterThan($from)) {
                $full = (int) $from->diffInMonths($end);
                $days = (int) $from->addMonthsNoOverflow($full)->diffInDays($end);
                $months = $full + ($days >= 15 ? 0.5 : 0);
            }
            $use = min($months, $period);
            $weighted += (float) $t->amount * $use / $period;
            $rows[] = ['date' => $t->txn_date, 'amount' => round((float) $t->amount, 2), 'months' => $months, 'pct' => round($use / $period * 100, 4)];
        }

        $invested = (float) $inv->total_invested;
        $scale = $invested > 0 ? (float) $inv->principal_balance / $invested : 0;   // part already cashed out earns nothing more
        $sharePct = $totalCapital > 0 ? $invested / $totalCapital : 0;
        $shareFull = $sharePct * $profit;                                            // M − K in the sheet
        $earned = $totalCapital > 0 ? $profit * $weighted / $totalCapital * $scale : 0;
        $already = (float) $inv->total_interest_earned;
        $interest = round(max(0, $earned - $already), 2);

        return [
            'as_of' => $end->toDateString(), 'period_months' => $period,
            'capital' => round((float) $inv->principal_balance, 2), 'total_invested' => round($invested, 2),
            'total_capital' => round($totalCapital, 2), 'profit' => round($profit, 2),
            'share_pct' => round($sharePct * 100, 4), 'share_full' => round($shareFull, 2),
            'deposits' => $rows, 'earned' => round($earned, 2), 'already_credited' => round($already, 2),
            'interest' => $interest, 'total' => round((float) $inv->principal_balance + (float) $inv->interest_balance + $interest, 2),
            'interest_balance' => round((float) $inv->interest_balance, 2),
        ];
    }

    /* GET /lending/cashout-sheet?as_of=&period=11&q=&page=&per_page=&sort=&dir=
       every active investment: capital · share % · profit share · months · interest earned · capital + interest (the capital-share sheet)
       totals: for shareholders = Σ capital + interest · for management = profit − Σ interest earned */
    public function cashoutSheet(Request $request)
    {
        $asOf = $request->query('as_of') ?: LendingCalculator::today();
        $period = max(1, (float) $request->query('period', 11));
        $q = trim((string) $request->query('q', ''));

        $invs = LendingInvestment::query()->with('member:id,code,name')->where('status', 'active')
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('reference_no', 'like', "%{$q}%")
                ->orWhereHas('member', fn ($m) => $m->where('name', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%"))))
            ->get();
        $rows = $invs->map(function (LendingInvestment $inv) use ($asOf, $period) {
            $s = $this->profitShare($inv, $asOf, $period);
            $amt = array_sum(array_column($s['deposits'], 'amount'));
            $months = $amt > 0 ? array_sum(array_map(fn ($d) => $d['amount'] * $d['months'], $s['deposits'])) / $amt : 0;
            return [
                'id' => $inv->id, 'reference_no' => $inv->reference_no, 'name' => $inv->member?->name, 'code' => $inv->member?->code,
                'date_invested' => $inv->date_invested, 'deposits' => count($s['deposits']),
                'capital' => $s['capital'], 'share_pct' => $s['share_pct'], 'share_full' => $s['share_full'],
                'months' => round($months, 2), 'months_pct' => round(min($months, $period) / $period * 100, 4),
                'earned' => $s['earned'], 'already_credited' => $s['already_credited'], 'interest' => $s['interest'],
                'capital_interest' => round($s['capital'] + $s['interest'] + $s['interest_balance'], 2),
                'cashed_out' => round((float) $inv->total_cashed_out, 2),
                '_profit' => $s['profit'], '_total_capital' => $s['total_capital'],
            ];
        });

        $sorts = ['reference_no', 'name', 'capital', 'share_pct', 'months', 'interest', 'capital_interest', 'cashed_out', 'date_invested'];
        $sort = in_array($request->query('sort'), $sorts, true) ? $request->query('sort') : 'reference_no';
        $desc = strtolower((string) $request->query('dir', 'desc')) !== 'asc';
        $rows = $rows->sortBy($sort, SORT_NATURAL | SORT_FLAG_CASE, $desc)->values();

        $profit = (float) ($rows->first()['_profit'] ?? 0);
        $totalCapital = (float) ($rows->first()['_total_capital'] ?? LendingInvestment::query()->sum('total_invested'));
        $sumInterest = (float) $rows->sum('interest') + (float) $rows->sum('already_credited');
        $totals = [
            'capital' => round($rows->sum('capital'), 2), 'interest' => round($rows->sum('interest'), 2),
            'capital_interest' => round($rows->sum('capital_interest'), 2), 'cashed_out' => round($rows->sum('cashed_out'), 2),
            'profit' => round($profit, 2), 'total_capital' => round($totalCapital, 2), 'pool' => round($totalCapital + $profit, 2),
            'for_management' => $q === '' ? round(max(0, $profit - $sumInterest), 2) : null,
        ];

        $per = min(100, max(10, (int) $request->query('per_page', 25)));
        $total = $rows->count();
        $page = min(max(1, (int) $request->query('page', 1)), max(1, (int) ceil($total / $per)));
        $pageRows = $rows->forPage($page, $per)->map(fn ($r) => array_diff_key($r, ['_profit' => 1, '_total_capital' => 1]))->values();

        return response()->json(['rows' => $pageRows, 'total' => $total, 'page' => $page, 'per_page' => $per,
            'as_of' => $asOf, 'period_months' => $period, 'totals' => $totals]);
    }

    /* GET /lending/investments/{id}/share?as_of=&period=11 */
    public function investmentShare(Request $request, int $id)
    {
        $inv = LendingInvestment::findOrFail($id);
        return response()->json($this->profitShare($inv, $request->query('as_of') ?: LendingCalculator::today(), (float) $request->query('period', 11)));
    }

    /* POST /lending/investments/{id}/cashout-share   { date, period, amount (empty = all) }
       credits the earned profit share as interest, then pays interest first, then principal · all = closes the investment */
    public function cashoutShare(Request $request, int $id)
    {
        $d = $request->validate([
            'date' => ['nullable', 'date'], 'period' => ['nullable', 'numeric', 'min:1', 'max:120'],
            'amount' => ['nullable', 'numeric', 'min:0.01'],
        ]);
        $date = $d['date'] ?? LendingCalculator::today();
        $me = $this->me($request);

        $res = DB::transaction(function () use ($id, $d, $date, $me) {
            $inv = LendingInvestment::query()->lockForUpdate()->findOrFail($id);
            abort_if($inv->status !== 'active', 422, "This investment is {$inv->status}.");
            $s = $this->profitShare($inv, $date, (float) ($d['period'] ?? 11));
            $now = now();
            $principal = (float) $inv->principal_balance;
            $interestBal = round((float) $inv->interest_balance + $s['interest'], 2);

            if ($s['interest'] > 0) {
                DB::table('t_lending_investment_txn')->insert([
                    'investment_id' => $inv->id, 'txn_type' => 'interest', 'txn_date' => $date, 'amount' => $s['interest'], 'days' => null,
                    'principal_after' => round($principal, 2), 'interest_after' => $interestBal,
                    'remarks' => "Profit share · {$s['share_pct']}% of " . number_format($s['profit'], 2) . " · period {$s['period_months']} mo",
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $want = isset($d['amount']) ? min((float) $d['amount'], $principal + $interestBal) : $principal + $interestBal;
            $payInt = round(min($want, $interestBal), 2);
            $payPrin = round(min($want - $payInt, $principal), 2);
            $interestBal = round($interestBal - $payInt, 2);
            $principal = round($principal - $payPrin, 2);
            foreach ([['cashout_interest', $payInt, 'Cash-out · interest'], ['cashout_principal', $payPrin, 'Cash-out · principal']] as [$type, $amt, $label]) {
                if ($amt <= 0) continue;
                DB::table('t_lending_investment_txn')->insert([
                    'investment_id' => $inv->id, 'txn_type' => $type, 'txn_date' => $date, 'amount' => $amt, 'days' => null,
                    'principal_after' => $type === 'cashout_interest' ? round($principal + $payPrin, 2) : $principal,
                    'interest_after' => $interestBal, 'remarks' => $label, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $closed = $principal <= 0.004 && $interestBal <= 0.004;
            $inv->forceFill([
                'principal_balance' => $principal, 'interest_balance' => $interestBal,
                'total_interest_earned' => round((float) $inv->total_interest_earned + $s['interest'], 2),
                'total_cashed_out' => round((float) $inv->total_cashed_out + $payInt + $payPrin, 2),
                'last_accrual_date' => $date,
            ] + ($closed ? ['status' => 'closed', 'closed_at' => $date] : []))->save();

            return ['paid' => round($payInt + $payPrin, 2), 'interest_paid' => $payInt, 'principal_paid' => $payPrin, 'closed' => $closed, 'share' => $s];
        });

        return response()->json(['message' => 'Cash-out of ' . number_format($res['paid'], 2) . ' saved.'] + $res);
    }

    /* GET /lending/loans?status=&member_id= */
    public function loans(Request $request)
    {
        $query = LendingLoan::query()->with('member:id,code,name,member_type')
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($request->query('member_id'), fn ($q, $v) => $q->where('member_id', $v))
            ->when(trim((string) $request->query('q')), fn ($q, $v) => $q->where(fn ($w) => $w->where('reference_no', 'like', "%{$v}%")
                ->orWhere('purpose', 'like', "%{$v}%")->orWhere('co_maker', 'like', "%{$v}%")->orWhere('collection_method', 'like', "%{$v}%")
                ->orWhereHas('member', fn ($m) => $m->where('name', 'like', "%{$v}%")->orWhere('code', 'like', "%{$v}%"))));

        // ?sort=&dir=asc|desc  (only these columns)
        $sorts = [
            'reference_no' => 'reference_no', 'date_released' => 'date_released', 'interest' => 'interest_rate', 'term' => 'dues',
            'principal' => 'principal', 'total_payable' => 'total_payable', 'amount_per_due' => 'amount_per_due',
            'total_paid' => 'total_paid', 'balance' => 'balance', 'deduction_mode' => 'deduction_mode', 'status' => 'status',
        ];
        $dir = strtolower((string) $request->query('dir')) === 'asc' ? 'asc' : 'desc';
        $sort = (string) $request->query('sort', '');
        if ($sort === 'member') {
            $query->orderBy(LendingMember::query()->select('name')->whereColumn('m_lending_member.id', 't_lending_loan.member_id'), $dir);
        } elseif (isset($sorts[$sort])) {
            $query->orderBy($sorts[$sort], $dir);
        }
        $query->orderByDesc('id');

        // ?page= → only that page is read from the database · totals = ALL the loans of the filter (not only the page)
        if ($request->filled('page')) {
            $t = (clone $query)->reorder()->toBase()
                ->selectRaw('COALESCE(SUM(principal),0) AS principal, COALESCE(SUM(total_payable),0) AS total_payable, COALESCE(SUM(total_paid),0) AS total_paid, COALESCE(SUM(balance),0) AS balance,
                    COALESCE(SUM(total_interest),0) AS total_interest')
                ->first();
            $totals = array_map(fn ($v) => round((float) $v, 2), (array) $t);
            return response()->json($this->pageOf($request, $query) + ['totals' => $totals]);
        }
        return response()->json($query->limit(1000)->get());
    }

    /* GET /lending/borrowers?status=&q=&page=&per_page=&sort=&dir=
       one row per BORROWER (all his loans summed): loans · principal · payable · paid · balance · open loans
       totals = ALL the borrowers of the filter (not only the page) · his loans: GET /lending/loans?member_id= */
    public function lendingBorrowers(Request $request)
    {
        $status = (string) $request->query('status', '');
        $q = trim((string) $request->query('q', ''));
        $loans = fn () => DB::table('t_lending_loan as L')->join('m_lending_member as M', 'M.id', '=', 'L.member_id')
            ->when($status !== '', fn ($w) => $w->where('L.status', $status))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('M.name', 'like', "%{$q}%")->orWhere('M.code', 'like', "%{$q}%")
                ->orWhere('L.reference_no', 'like', "%{$q}%")));
        $query = $loans()->groupBy('M.id', 'M.name', 'M.code', 'M.member_type')
            ->select(['M.id', 'M.name', 'M.code', 'M.member_type'])
            ->selectRaw("COUNT(*) AS loans, SUM(L.status = 'released') AS open_loans, MAX(L.date_released) AS last_released,
                ROUND(SUM(L.principal), 2) AS principal, ROUND(SUM(L.total_payable), 2) AS total_payable,
                ROUND(SUM(L.total_paid), 2) AS total_paid, ROUND(SUM(L.balance), 2) AS balance,
                GROUP_CONCAT(L.reference_no ORDER BY L.id DESC SEPARATOR ', ') AS refs");
        $sorts = ['name' => 'M.name', 'loans' => 'loans', 'open_loans' => 'open_loans', 'last_released' => 'last_released', 'principal' => 'principal',
            'total_payable' => 'total_payable', 'total_paid' => 'total_paid', 'balance' => 'balance'];
        $dir = strtolower((string) $request->query('dir')) === 'asc' ? 'asc' : 'desc';
        $sort = (string) $request->query('sort', '');
        isset($sorts[$sort]) ? $query->orderBy($sorts[$sort], $dir) : $query->orderByDesc('balance');
        $query->orderBy('M.name');

        $t = $loans()->selectRaw('COUNT(*) AS loans, COALESCE(SUM(L.principal),0) AS principal, COALESCE(SUM(L.total_payable),0) AS total_payable,
            COALESCE(SUM(L.total_paid),0) AS total_paid, COALESCE(SUM(L.balance),0) AS balance')->first();
        $totals = array_map(fn ($v) => round((float) $v, 2), (array) $t);
        if ($request->boolean('all')) return response()->json(['rows' => $query->get(), 'totals' => $totals]);   // print: every borrower
        return response()->json($this->pageOf($request, $query) + ['totals' => $totals]);
    }

    /* ================= LENDING REPORTS: Income Statement · Journal · Ledger =================
       built from the lending records themselves (no manual entries), cash basis:
         loan released          Dr Loans Receivable          Cr Cash                       (principal of the dues, like Total Lent)
         loan payment           Dr Cash                      Cr Loans Receivable (principal) · Interest Income (a penalty counts as interest)
         deposit / top-up       Dr Cash                      Cr Investors' Capital
         profit share credited  Dr Investors' Interest Share Cr Interest Payable to Investors
         cash-out · interest    Dr Interest Payable          Cr Cash
         cash-out · principal   Dr Investors' Capital        Cr Cash
       GET /lending/reports/income-statement?from=&to=   GET /lending/reports/journal?from=&to=&q=   GET /lending/reports/ledger?account=&from=&to= */
    const LENDING_ACCOUNTS = [
        '1000' => ['Cash', 'D', 'Asset'], '1100' => ['Loans Receivable', 'D', 'Asset'],
        '2100' => ['Interest Payable to Investors', 'C', 'Liability'], '3000' => ["Investors' Capital", 'C', 'Equity'],
        '4000' => ['Interest Income', 'C', 'Income'], // '4100' => ['Penalty Income', 'C', 'Income'],   (no penalty income: a penalty is interest)
        '5000' => ["Investors' Interest Share", 'D', 'Expense'],
    ];

    /** every journal entry (date order) between two dates (null = from the start) → [{date, ref, name, type, description, lines: [[account, dr, cr]]}] */
    private function lendingEntries(?string $from, string $to): array
    {
        $live = ['released', 'paid'];
        $out = [];
        $add = function ($date, $ref, $name, $type, $desc, array $lines, $sort) use (&$out) {
            $lines = array_values(array_filter($lines, fn ($l) => round($l[1], 2) != 0 || round($l[2], 2) != 0));
            if ($lines) $out[] = ['date' => substr((string) $date, 0, 10), 'ref' => $ref, 'name' => $name, 'type' => $type, 'description' => $desc, 'lines' => $lines, '_s' => $sort];
        };
        $between = fn ($q, $col) => $q->whereDate($col, '<=', $to)->when($from, fn ($w) => $w->whereDate($col, '>=', $from));

        // loans released
        $rel = DB::table('t_lending_loan as L')->leftJoin('m_lending_member as M', 'M.id', '=', 'L.member_id')
            ->leftJoin(DB::raw('(SELECT loan_id, SUM(principal_due) p FROM t_lending_loan_schedule GROUP BY loan_id) AS X'), 'X.loan_id', '=', 'L.id')
            ->whereIn('L.status', $live)->whereNotNull('L.date_released');
        foreach ($between($rel, 'L.date_released')->get(['L.id', 'L.reference_no', 'L.date_released', 'L.principal', 'X.p', 'M.name']) as $l) {
            $amt = round((float) ($l->p ?? $l->principal), 2);
            $add($l->date_released, $l->reference_no, $l->name, 'Loan released', "Loan {$l->reference_no} released to {$l->name}", [['1100', $amt, 0], ['1000', 0, $amt]], "1-{$l->id}");
        }
        // loan payments
        $pay = DB::table('t_lending_loan_payment as P')->join('t_lending_loan as L', 'L.id', '=', 'P.loan_id')->leftJoin('m_lending_member as M', 'M.id', '=', 'L.member_id')
            ->leftJoin('t_lending_loan_schedule as S', 'S.id', '=', 'P.schedule_id')->whereIn('L.status', $live);
        foreach ($between($pay, 'P.payment_date')->get(['P.id', 'P.payment_date', 'P.amount', 'P.principal_paid', 'P.penalty_paid', 'P.or_number', 'P.source', 'L.reference_no', 'M.name', 'S.due_no']) as $p) {
            $amt = round((float) $p->amount, 2);
            $prin = round((float) $p->principal_paid, 2);
            $pen = round((float) $p->penalty_paid, 2);
            $int = round($amt - $prin, 2);                                         // the rest of the due payment = interest
            // the penalty is paid ON TOP of the due (not inside P.amount): cash = due + penalty · the penalty counts as interest
            $desc = "Payment {$p->reference_no}" . ($p->due_no ? " · due #{$p->due_no}" : '') . " · {$p->name}" . ($p->or_number ? " · OR {$p->or_number}" : '') . ($p->source === 'payroll' ? ' · payroll' : '');
            $add($p->payment_date, $p->reference_no, $p->name, 'Loan payment', $desc, [['1000', round($amt + $pen, 2), 0], ['1100', 0, $prin], ['4000', 0, round($int + $pen, 2)]], "2-{$p->id}");
        }
        // investments
        $map = [
            'deposit' => ['Deposit', fn ($a) => [['1000', $a, 0], ['3000', 0, $a]]], 'top_up' => ['Top-up', fn ($a) => [['1000', $a, 0], ['3000', 0, $a]]],
            'interest' => ['Profit share credited', fn ($a) => [['5000', $a, 0], ['2100', 0, $a]]],
            'cashout_interest' => ['Cash-out · interest', fn ($a) => [['2100', $a, 0], ['1000', 0, $a]]],
            'cashout_principal' => ['Cash-out · principal', fn ($a) => [['3000', $a, 0], ['1000', 0, $a]]],
        ];
        $txn = DB::table('t_lending_investment_txn as T')->join('t_lending_investment as I', 'I.id', '=', 'T.investment_id')->leftJoin('m_lending_member as M', 'M.id', '=', 'I.member_id')
            ->whereIn('T.txn_type', array_keys($map));
        foreach ($between($txn, 'T.txn_date')->get(['T.id', 'T.txn_type', 'T.txn_date', 'T.amount', 'I.reference_no', 'M.name']) as $t) {
            [$label, $lines] = $map[$t->txn_type];
            $amt = round((float) $t->amount, 2);
            $add($t->txn_date, $t->reference_no, $t->name, $label, "{$label} · {$t->reference_no} · {$t->name}", $lines($amt), "3-{$t->id}");
        }
        usort($out, fn ($a, $b) => [$a['date'], $a['_s']] <=> [$b['date'], $b['_s']]);
        return $out;
    }

    private function reportRange(Request $request): array
    {
        $today = LendingCalculator::today();
        $from = $request->query('from') ?: substr($today, 0, 4) . '-01-01';
        $to = $request->query('to') ?: $today;
        abort_if($to < $from, 422, 'The "to" date is before the "from" date.');
        return [$from, $to];
    }

    public function lendingIncomeStatement(Request $request)
    {
        [$from, $to] = $this->reportRange($request);
        $sum = array_fill_keys(array_keys(self::LENDING_ACCOUNTS), 0.0);
        foreach ($this->lendingEntries($from, $to) as $e) foreach ($e['lines'] as [$acc, $dr, $cr]) $sum[$acc] += $dr - $cr;
        $line = fn ($acc) => ['account' => $acc, 'name' => self::LENDING_ACCOUNTS[$acc][0], 'amount' => round(self::LENDING_ACCOUNTS[$acc][1] === 'C' ? -$sum[$acc] : $sum[$acc], 2)];
        $income = [$line('4000')]; // , $line('4100') (no penalty income)
        $expense = [$line('5000')];
        $ti = round(array_sum(array_column($income, 'amount')), 2);
        $te = round(array_sum(array_column($expense, 'amount')), 2);
        return response()->json(['from' => $from, 'to' => $to, 'income' => $income, 'expenses' => $expense,
            'total_income' => $ti, 'total_expenses' => $te, 'net_income' => round($ti - $te, 2)]);
    }

    public function lendingJournal(Request $request)
    {
        [$from, $to] = $this->reportRange($request);
        $q = mb_strtolower(trim((string) $request->query('q', '')));
        $rows = [];
        $dr = $cr = 0.0;
        foreach ($this->lendingEntries($from, $to) as $n => $e) {
            if ($q !== '' && !str_contains(mb_strtolower("{$e['ref']} {$e['name']} {$e['type']} {$e['description']}"), $q)) continue;
            foreach ($e['lines'] as $i => [$acc, $d, $c]) {
                $rows[] = ['entry' => $n + 1, 'first' => $i === 0, 'date' => $e['date'], 'ref' => $e['ref'], 'type' => $e['type'],
                    'description' => $i === 0 ? $e['description'] : '', 'account' => $acc, 'account_name' => self::LENDING_ACCOUNTS[$acc][0],
                    'debit' => round($d, 2), 'credit' => round($c, 2)];
                $dr += $d; $cr += $c;
            }
        }
        return response()->json(['from' => $from, 'to' => $to, 'rows' => $rows, 'total_debit' => round($dr, 2), 'total_credit' => round($cr, 2)]);
    }

    public function lendingLedger(Request $request)
    {
        [$from, $to] = $this->reportRange($request);
        $acc = (string) $request->query('account', '1000');
        abort_unless(isset(self::LENDING_ACCOUNTS[$acc]), 422, 'Unknown account.');
        [$name, $normal] = self::LENDING_ACCOUNTS[$acc];
        $sign = $normal === 'D' ? 1 : -1;
        $opening = 0.0;
        $before = date('Y-m-d', strtotime("{$from} -1 day"));
        foreach ($this->lendingEntries(null, $before) as $e) foreach ($e['lines'] as [$a, $d, $c]) if ($a === $acc) $opening += $sign * ($d - $c);
        $bal = round($opening, 2);
        $rows = [];
        $dr = $cr = 0.0;
        foreach ($this->lendingEntries($from, $to) as $e) {
            foreach ($e['lines'] as [$a, $d, $c]) {
                if ($a !== $acc) continue;
                $bal = round($bal + $sign * ($d - $c), 2);
                $dr += $d; $cr += $c;
                $rows[] = ['date' => $e['date'], 'ref' => $e['ref'], 'type' => $e['type'], 'description' => $e['description'],
                    'debit' => round($d, 2), 'credit' => round($c, 2), 'balance' => $bal];
            }
        }
        return response()->json(['from' => $from, 'to' => $to, 'account' => $acc, 'account_name' => $name, 'normal' => $normal,
            'accounts' => collect(self::LENDING_ACCOUNTS)->map(fn ($v, $k) => ['code' => (string) $k, 'name' => $v[0], 'group' => $v[2]])->values(),
            'opening' => round($opening, 2), 'rows' => $rows, 'total_debit' => round($dr, 2), 'total_credit' => round($cr, 2), 'closing' => $bal]);
    }

    /* GET /lending/collections?from=&to=&q=&page=&per_page=&sort=&dir=&all=1
       COLLECTION tab = the ACKNOWLEDGEMENT REPORT: every loan payment · NO · DATE · AR NO · LOAN NO. · NAME · PAYMENT # · PRINCIPAL · INTEREST · AMOUNT
       a payment saved without its split → interest first (up to the due's interest), the rest principal · totals = ALL the rows of the filter */
    public function lendingCollections(Request $request)
    {
        $from = $request->query('from');
        $to = $request->query('to');
        $q = trim((string) $request->query('q', ''));
        $split = "(P.principal_paid = 0 AND P.interest_paid = 0 AND P.amount > 0)";
        // same split as the Ledger: interest = amount − principal (a penalty counts as interest)
        $pen = "0";
        $int = "CASE WHEN {$split} THEN LEAST(P.amount, COALESCE(S.interest_due, 0)) ELSE P.amount - P.principal_paid END";
        $prin = "CASE WHEN {$split} THEN P.amount - LEAST(P.amount, COALESCE(S.interest_due, 0)) ELSE P.principal_paid END";
        $base = fn () => DB::table('t_lending_loan_payment as P')->join('t_lending_loan as L', 'L.id', '=', 'P.loan_id')
            ->leftJoin('m_lending_member as M', 'M.id', '=', 'L.member_id')->leftJoin('t_lending_loan_schedule as S', 'S.id', '=', 'P.schedule_id')
            ->whereIn('L.status', self::LENDING_LIVE)                                     // same loans as the Ledger and the dashboard
            ->when($from, fn ($w) => $w->whereDate('P.payment_date', '>=', $from))
            ->when($to, fn ($w) => $w->whereDate('P.payment_date', '<=', $to))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('L.reference_no', 'like', "%{$q}%")->orWhere('M.name', 'like', "%{$q}%")
                ->orWhere('M.code', 'like', "%{$q}%")->orWhere('P.or_number', 'like', "%{$q}%")));
        $query = $base()->selectRaw("P.id, P.loan_id, P.payment_date AS date, P.or_number AS ar_no, L.reference_no AS loan_no, M.name, S.due_no AS payment_no,
                ROUND({$prin}, 2) AS principal, ROUND({$int}, 2) AS interest, ROUND({$pen}, 2) AS penalty, ROUND(P.amount, 2) AS amount, P.source");
        $sorts = ['date' => 'P.payment_date', 'ar_no' => 'P.or_number', 'loan_no' => 'L.reference_no', 'name' => 'M.name', 'payment_no' => 'S.due_no',
            'principal' => 'principal', 'interest' => 'interest', 'penalty' => 'penalty', 'amount' => 'P.amount'];
        $sort = (string) $request->query('sort', '');
        $dir = strtolower((string) $request->query('dir')) === 'desc' ? 'desc' : 'asc';
        isset($sorts[$sort]) ? $query->orderBy($sorts[$sort], $dir) : $query->orderBy('P.payment_date');
        $query->orderBy('P.id');
        $t = $base()->selectRaw("COUNT(*) AS payments, COALESCE(SUM({$prin}),0) AS principal, COALESCE(SUM({$int}),0) AS interest, COALESCE(SUM({$pen}),0) AS penalty, COALESCE(SUM(P.amount),0) AS amount")->first();
        $totals = ['payments' => (int) $t->payments, 'principal' => round((float) $t->principal, 2), 'interest' => round((float) $t->interest, 2), 'penalty' => round((float) $t->penalty, 2), 'amount' => round((float) $t->amount, 2)];
        if ($request->boolean('all')) return response()->json(['rows' => $query->get(), 'totals' => $totals]);
        return response()->json($this->pageOf($request, $query) + ['totals' => $totals]);
    }

    /* ================= HR → PO and Insurance (payroll deductions) =================
       GET /hr/po?from=&to=&employee_id=&type=     POST /hr/po     PUT /hr/po/{id}     DELETE /hr/po/{id}
       GET /hr/insurance?employee_id=&active=      POST /hr/insurance  PUT /hr/insurance/{id}  DELETE /hr/insurance/{id}
       PO: allowance = added to the pay · utang = deducted · in the payroll whose period has its date
       Insurance: amount a month, for term months from the start month, at the chosen cut-off (none = every cut-off, split)
                  dividend half = the company pays half (employee half deducted) */
    public function poList(Request $request)
    {
        $rows = DB::table('t_employee_po as P')->join('m_employee as E', 'E.id', '=', 'P.employee_id')
            ->when($request->query('from'), fn ($q, $v) => $q->whereDate('P.po_date', '>=', $v))
            ->when($request->query('to'), fn ($q, $v) => $q->whereDate('P.po_date', '<=', $v))
            ->when($request->query('employee_id'), fn ($q, $v) => $q->where('P.employee_id', $v))
            ->when($request->query('type'), fn ($q, $v) => $q->where('P.type', $v))
            ->orderByDesc('P.po_date')->orderByDesc('P.id')
            ->get(['P.*', 'E.last_name', 'E.first_name', 'E.company_caid']);
        // the payroll it is in (period has its date) · approved = locked
        foreach ($rows as $r) {
            $run = $this->runOfDate($r->employee_id, $r->po_date);
            $r->payroll = $run?->code;
            $r->locked = $run && in_array($run->status, ['approved', 'released'], true);
        }
        return response()->json($rows);
    }

    public function poSave(Request $request, ?int $id = null)
    {
        $d = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:m_employee,id'], 'po_date' => ['required', 'date'],
            'type' => ['required', 'in:allowance,utang'], 'amount' => ['required', 'numeric', 'min:0.01'],
            'remarks' => ['nullable', 'string', 'max:255'],
        ]);
        if ($id) {
            $old = DB::table('t_employee_po')->find($id);
            abort_unless($old, 404, 'PO not found.');
            $this->poNotLocked($old->employee_id, $old->po_date);
        }
        $this->poNotLocked($d['employee_id'], $d['po_date']);
        $row = $d + ['updated_at' => now()];
        if ($id) DB::table('t_employee_po')->where('id', $id)->update($row);
        else $id = DB::table('t_employee_po')->insertGetId($row + ['created_by' => $this->me($request), 'created_at' => now()]);
        return response()->json(['message' => 'PO saved. Recompute the payroll of that cut-off.', 'id' => $id]);
    }

    public function poDelete(int $id)
    {
        $old = DB::table('t_employee_po')->find($id);
        abort_unless($old, 404, 'PO not found.');
        $this->poNotLocked($old->employee_id, $old->po_date);
        DB::table('t_employee_po')->where('id', $id)->delete();
        return response()->json(['message' => 'PO deleted. Recompute the payroll of that cut-off.']);
    }

    /** the payroll run of this employee whose period has the date (latest) */
    private function runOfDate(int $employeeId, $date): ?PayrollRun
    {
        return PayrollRun::query()->whereDate('period_from', '<=', $date)->whereDate('period_to', '>=', $date)
            ->whereHas('items', fn ($q) => $q->where('employee_id', $employeeId))->orderByDesc('id')->first()
            ?? PayrollRun::query()->whereDate('period_from', '<=', $date)->whereDate('period_to', '>=', $date)->orderByDesc('id')->first();
    }

    private function poNotLocked(int $employeeId, $date): void
    {
        $run = $this->runOfDate($employeeId, $date);
        if ($run && in_array($run->status, ['approved', 'released'], true)) {
            abort(422, "That date is in payroll {$run->code}, which is already {$run->status}. Use a date of an open payroll.");
        }
    }

    public function insuranceList(Request $request)
    {
        $rows = DB::table('t_employee_insurance as I')->join('m_employee as E', 'E.id', '=', 'I.employee_id')
            ->leftJoin('m_payroll_cutoff as C', 'C.id', '=', 'I.cutoff_id')
            ->when($request->query('employee_id'), fn ($q, $v) => $q->where('I.employee_id', $v))
            ->when($request->query('active') !== null && $request->query('active') !== '', fn ($q) => $q->where('I.is_active', $request->boolean('active')))
            ->orderBy('E.last_name')->orderByDesc('I.start_date')
            ->get(['I.*', 'E.last_name', 'E.first_name', 'E.company_caid', 'C.code as cutoff_code', 'C.name as cutoff_name']);
        $today = LendingCalculator::today();
        foreach ($rows as $r) {
            $start = CarbonImmutable::parse($r->start_date)->startOfMonth();
            $r->end_month = $start->addMonths(max(1, (int) $r->term_months) - 1)->format('Y-m');
            $done = $start->diffInMonths(CarbonImmutable::parse($today)->startOfMonth(), false) + 1;
            $r->months_done = (int) max(0, min((int) $r->term_months, $done));
            // amount = whole-term total · shares are a month (amount ÷ term)
            $mo = \App\Services\PayrollCalculator::insuranceMonth($r, 0);
            $r->monthly = $mo['total'];
            $r->employee_share = $mo['ee'];
            $r->company_share = $mo['co'];
        }
        return response()->json($rows);
    }

    public function insuranceSave(Request $request, ?int $id = null)
    {
        $d = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:m_employee,id'], 'description' => ['required', 'string', 'max:150'],
            'amount' => ['required', 'numeric', 'min:0.01'], 'term_months' => ['required', 'integer', 'min:1', 'max:600'],
            'start_date' => ['required', 'date'], 'dividend' => ['required', 'in:none,half'],
            'cutoff_id' => ['nullable', 'integer'], 'is_active' => ['boolean'],
        ]);
        $row = $d + ['is_active' => $d['is_active'] ?? true, 'updated_at' => now()];
        if ($id) DB::table('t_employee_insurance')->where('id', $id)->update($row);
        else $id = DB::table('t_employee_insurance')->insertGetId($row + ['created_by' => $this->me($request), 'created_at' => now()]);
        return response()->json(['message' => 'Insurance saved. Recompute the open payroll.', 'id' => $id]);
    }

    /* GET /hr/insurance/{id}/schedule   every month of the term: due (employee share), paid via payroll / manual, balance, status */
    public function insuranceSchedule(int $id)
    {
        $ins = DB::table('t_employee_insurance')->where('id', $id)->first();
        if (!$ins) abort(404, 'Insurance not found.');
        $start = CarbonImmutable::parse($ins->start_date)->startOfMonth();
        $now = CarbonImmutable::parse(LendingCalculator::today())->startOfMonth();
        $pays = DB::table('t_employee_insurance_payment')->where('insurance_id', $id)->orderBy('paid_date')->orderBy('id')->get()->groupBy(fn ($p) => substr($p->month, 0, 7));
        // payroll deductions of approved payrolls, by month (with the payroll code)
        $runs = DB::table('t_payroll_item_line as L')
            ->join('t_payroll_item as I', 'I.id', '=', 'L.payroll_item_id')
            ->join('t_payroll_run as R', 'R.id', '=', 'I.payroll_run_id')
            ->where('L.reference_type', 'employee_insurance')->where('L.reference_id', $id)->where('L.code', 'INSURANCE')
            ->whereIn('R.status', ['approved', 'released'])
            ->get(['L.amount', 'R.code', 'R.period_to', 'R.pay_date'])->groupBy(fn ($r) => substr((string) $r->period_to, 0, 7));
        $months = [];
        $tot = ['due' => 0, 'company' => 0, 'payroll' => 0, 'manual' => 0, 'balance' => 0];
        for ($k = 0; $k < max(1, (int) $ins->term_months); $k++) {
            $m = $start->addMonths($k);
            $ym = $m->format('Y-m');
            ['ee' => $due, 'co' => $co] = \App\Services\PayrollCalculator::insuranceMonth($ins, $k);
            $byPayroll = round((float) ($runs[$ym] ?? collect())->sum('amount'), 2);
            $manual = round((float) ($pays[$ym] ?? collect())->sum('amount'), 2);
            $bal = round(max(0, $due - $byPayroll - $manual), 2);
            $status = $bal <= 0 ? 'paid' : ($byPayroll + $manual > 0 ? 'partial' : ($m->greaterThan($now) ? 'upcoming' : 'unpaid'));
            $months[] = ['no' => $k + 1, 'month' => $ym, 'due' => $due, 'company' => $co, 'payroll' => $byPayroll, 'manual' => $manual, 'balance' => $bal, 'status' => $status,
                'payrolls' => ($runs[$ym] ?? collect())->map(fn ($r) => ['code' => $r->code, 'amount' => round((float) $r->amount, 2), 'pay_date' => $r->pay_date])->values(),
                'payments' => ($pays[$ym] ?? collect())->map(fn ($p) => ['id' => $p->id, 'amount' => round((float) $p->amount, 2), 'paid_date' => $p->paid_date, 'or_number' => $p->or_number, 'remarks' => $p->remarks])->values()];
            foreach (['due' => $due, 'company' => $co, 'payroll' => $byPayroll, 'manual' => $manual, 'balance' => $bal] as $key => $v) $tot[$key] = round($tot[$key] + $v, 2);
        }
        return response()->json(['months' => $months, 'totals' => $tot]);
    }

    /* POST /hr/insurance/{id}/payments   { month: "2026-12", amount, paid_date, or_number, remarks }  paid outside the payroll */
    public function insurancePay(Request $request, int $id)
    {
        $d = $request->validate([
            'month' => ['required', 'date_format:Y-m'], 'amount' => ['required', 'numeric', 'min:0.01'], 'paid_date' => ['required', 'date'],
            'or_number' => ['nullable', 'string', 'max:50'], 'remarks' => ['nullable', 'string', 'max:255'],
        ]);
        $ins = DB::table('t_employee_insurance')->where('id', $id)->first();
        if (!$ins) abort(404, 'Insurance not found.');
        $start = CarbonImmutable::parse($ins->start_date)->startOfMonth();
        $m = CarbonImmutable::parse("{$d['month']}-01");
        if ($m->lessThan($start) || $m->greaterThan($start->addMonths(max(1, (int) $ins->term_months) - 1))) abort(422, 'That month is outside the term.');
        $due = \App\Services\PayrollCalculator::insuranceMonth($ins, $start->diffInMonths($m))['ee'];
        $paid = $this->payrollCalc->insurancePaid($id, $d['month']);
        $left = round($due - $paid['manual'] - $paid['payroll'], 2);
        if ($left <= 0) abort(422, 'That month is already paid.');
        if ((float) $d['amount'] > $left + 0.005) abort(422, 'More than the balance of the month (' . number_format($left, 2) . ').');
        DB::table('t_employee_insurance_payment')->insert([
            'insurance_id' => $id, 'month' => $m->toDateString(), 'amount' => round((float) $d['amount'], 2), 'paid_date' => $d['paid_date'],
            'or_number' => $d['or_number'] ?? null, 'remarks' => $d['remarks'] ?? null, 'created_by' => $this->me($request), 'created_at' => now(), 'updated_at' => now(),
        ]);
        return response()->json(['message' => 'Payment recorded. An open payroll of that month deducts only the balance after Recompute.']);
    }

    /* DELETE /hr/insurance/payments/{id}   a manual payment (payroll deductions are undone from the payroll) */
    public function insurancePaymentDelete(int $id)
    {
        DB::table('t_employee_insurance_payment')->where('id', $id)->delete();
        return response()->json(['message' => 'Payment deleted.']);
    }

    public function insuranceDelete(int $id)
    {
        DB::table('t_employee_insurance')->where('id', $id)->delete();
        return response()->json(['message' => 'Insurance deleted. Approved payrolls keep what they deducted.']);
    }

    /** one page of a query: { rows, total, page, per_page } · per_page 10–100 */
    private function pageOf(Request $request, $query, ?callable $map = null): array
    {
        $per = min(100, max(10, (int) $request->query('per_page', 25)));
        $count = clone $query;
        $total = ($count instanceof \Illuminate\Database\Eloquent\Builder ? $count->toBase() : $count)->getCountForPagination();
        $page = min(max(1, (int) $request->query('page', 1)), max(1, (int) ceil($total / $per)));
        $rows = $query->forPage($page, $per)->get();
        return ['rows' => $map ? $rows->map($map)->values() : $rows, 'total' => $total, 'page' => $page, 'per_page' => $per];
    }

    /* GET /lending/loans/{id} */
    public function loan(int $id)
    {
        return response()->json(LendingLoan::with('member', 'schedules', 'payments')->findOrFail($id));
    }

    /* POST /lending/loans/preview   the computation before applying */
    public function previewLoan(Request $request)
    {
        $d = $this->loanInput($request);
        $setting = !empty($d['lending_setting_id']) ? LendingSetting::find($d['lending_setting_id']) : null;
        $terms = $this->attempt(fn () => $this->lending->loanTerms((float) $d['principal'], $d['interest_type'] ?? $setting?->interest_type ?? 'per_month',
            (float) ($d['interest_rate'] ?? $setting?->interest_rate ?? 0), (float) ($d['fixed_interest'] ?? $setting?->fixed_interest ?? 0),
            (int) $d['term_months'], $d['date_released'] ?? LendingCalculator::today(), $d['due_frequency'] ?? 'monthly'));
        return response()->json($terms);
    }

    /* POST /lending/loans   apply (pending) */
    public function applyLoan(Request $request)
    {
        $d = $this->loanInput($request);
        $setting = !empty($d['lending_setting_id']) ? LendingSetting::find($d['lending_setting_id']) : null;
        if ($setting && $d['principal'] < (float) $setting->min_amount) abort(422, 'Below the minimum amount of ' . number_format($setting->min_amount, 2) . '.');
        if ($setting && $setting->max_amount && $d['principal'] > (float) $setting->max_amount) abort(422, 'Above the maximum amount of ' . number_format($setting->max_amount, 2) . '.');
        // if ($setting && $setting->max_term_months && $d['term_months'] > $setting->max_term_months) abort(422, "Longest term is {$setting->max_term_months} month(s).");
        // term_months is the NUMBER OF DUES for flat / weekly / twice-a-month loans → compare in months (22 weekly dues ≈ 5.1 months)
        if ($setting && $setting->max_term_months) {
            $freq = $d['due_frequency'] ?? 'monthly';
            $type = $d['interest_type'] ?? $setting->interest_type;
            $n = (int) $d['term_months'];
            $months = ($type === 'flat' || $freq === 'weekly') ? match ($freq) { 'weekly' => $n * 7 / 30.4375, 'semi_monthly' => $n / 2, default => $n } : $n;
            if ($months > (float) $setting->max_term_months + 0.01) {
                $label = ['weekly' => 'weekly', 'semi_monthly' => 'twice-a-month', 'monthly' => 'monthly'][$freq] ?? $freq;
                abort(422, "{$setting->name}: longest term is {$setting->max_term_months} month(s). This loan is " . round($months, 1) . " month(s) ({$n} {$label} dues).");
            }
        }
        $member = $this->memberFrom($request);
        $loan = $this->attempt(fn () => $this->lending->applyLoan($member, $d, $this->me($request)));
        return response()->json(['message' => "Loan {$loan->reference_no} filed.", 'loan' => $loan]);
    }

    private function loanInput(Request $request): array
    {
        return $request->validate([
            // flat loans: term_months = the number of dues (Excel "Terms"), the rate is per due
            'principal' => ['required', 'numeric', 'min:1'], 'term_months' => ['required', 'integer', 'min:1', 'max:120'],
            'lending_setting_id' => ['nullable', 'integer', 'exists:m_lending_setting,id'],
            'interest_type' => ['nullable', 'in:per_day,per_month,fixed,flat'], 'interest_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'fixed_interest' => ['nullable', 'numeric', 'min:0'], 'penalty_rate_per_day' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'due_frequency' => ['nullable', 'in:monthly,semi_monthly,weekly'], 'deduction_mode' => ['nullable', 'in:payroll,manual'],
            'date_released' => ['nullable', 'date'], 'purpose' => ['nullable', 'string', 'max:255'],
            'co_maker' => ['nullable', 'string', 'max:150'], 'collection_method' => ['nullable', 'string', 'max:30'],
        ]);
    }

    /* PUT /lending/loans/{id}/{action}   action = approve | reject | cancel */
    public function decideLoan(Request $request, int $id, string $action)
    {
        abort_unless(in_array($action, ['approve', 'reject', 'cancel'], true), 404);
        $d = $request->validate(['remarks' => ['nullable', 'string', 'max:255'], 'deduction_mode' => ['nullable', 'in:payroll,manual']]);
        $loan = LendingLoan::findOrFail($id);
        $allowed = ['approve' => ['pending'], 'reject' => ['pending'], 'cancel' => ['pending', 'approved']][$action];
        if (!in_array($loan->status, $allowed, true)) abort(422, "This loan is already {$loan->status}.");
        $loan->update([
            'status' => ['approve' => 'approved', 'reject' => 'rejected', 'cancel' => 'cancelled'][$action],
            'deduction_mode' => $loan->employee_id ? ($d['deduction_mode'] ?? $loan->deduction_mode) : 'manual',
            'approved_by' => $this->me($request), 'approved_at' => $this->now(), 'approver_remarks' => $d['remarks'] ?? null,
        ]);
        return response()->json(['message' => 'Loan ' . $loan->status . '.']);
    }

    /* POST /lending/loans/{id}/release   { date }  builds the schedule */
    public function releaseLoan(Request $request, int $id)
    {
        $d = $request->validate(['date' => ['nullable', 'date']]);
        $loan = $this->attempt(fn () => $this->lending->release(LendingLoan::findOrFail($id), $d['date'] ?? LendingCalculator::today(), $this->me($request)));
        return response()->json(['message' => 'Loan released.', 'loan' => $loan]);
    }

    /* POST /lending/loans/{id}/payments   manual payment { amount, date, or_number, remarks } */
    /* GET /lending/dues?type=overdue|due_today&q=&page=&per_page=   unpaid dues of released loans, one page at a time */
    public function lendingDues(Request $request)
    {
        $today = LendingCalculator::today();
        $base = fn () => DB::table('t_lending_loan_schedule as S')->join('t_lending_loan as L', 'L.id', '=', 'S.loan_id')
            ->join('m_lending_member as M', 'M.id', '=', 'L.member_id')
            ->where('S.status', '<>', 'paid')->where('L.status', 'released');
        $q = trim((string) $request->query('q', ''));
        $query = $base()->where('S.due_date', $request->query('type') === 'due_today' ? '=' : '<', $today)
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('L.reference_no', 'like', "%{$q}%")
                ->orWhere('M.name', 'like', "%{$q}%")->orWhere('M.code', 'like', "%{$q}%")))
            ->orderBy('S.due_date')->orderBy('M.name')->orderBy('S.id')
            ->select(['S.id', 'L.id as loan_id', 'L.reference_no', 'L.deduction_mode', 'M.code', 'M.name', 'S.due_no', 'S.due_date',
                DB::raw('ROUND(S.amount_due - S.amount_paid, 2) AS amount'), 'S.penalty', DB::raw("DATEDIFF('{$today}', S.due_date) AS days_late")]);

        return response()->json($this->pageOf($request, $query) + [
            'overdue_count'   => $base()->where('S.due_date', '<', $today)->count(),
            'due_today_count' => $base()->where('S.due_date', $today)->count(),
        ]);
    }

    /* GET /lending/payments?loan_id=&member_id=&q=   loan payments to pick from (Pay → link a payment to a due) */
    public function lendingPayments(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $rows = DB::table('t_lending_loan_payment as P')
            ->join('t_lending_loan as L', 'L.id', '=', 'P.loan_id')
            ->join('m_lending_member as M', 'M.id', '=', 'L.member_id')
            ->leftJoin('t_lending_loan_schedule as S', 'S.id', '=', 'P.schedule_id')
            ->when($request->filled('member_id'), fn ($w) => $w->where('L.member_id', (int) $request->query('member_id')))
            ->when($request->filled('loan_id'), fn ($w) => $w->where('P.loan_id', (int) $request->query('loan_id')))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('P.or_number', 'like', "%{$q}%")->orWhere('L.reference_no', 'like', "%{$q}%")
                ->orWhere('M.name', 'like', "%{$q}%")->orWhere('M.code', 'like', "%{$q}%")))
            ->orderByDesc('P.payment_date')->orderByDesc('P.id')->limit(300)
            ->get(['P.id', 'P.loan_id', 'P.schedule_id', 'P.payment_date', 'P.amount', 'P.payment_type', 'P.or_number', 'P.remarks',
                'L.reference_no', 'M.name', 'M.code', 'S.due_no']);
        return response()->json($rows);
    }

    /* POST /lending/loans/{id}/link-payment   { payment_id, schedule_id }
       moves the payment to this loan + due, then recomputes both loans (dues filled oldest first, paid, balance, status) */
    public function linkLoanPayment(Request $request, int $id)
    {
        $d = $request->validate([
            'payment_id' => ['required', 'integer', 'exists:t_lending_loan_payment,id'],
            'schedule_id' => ['required', 'integer', 'exists:t_lending_loan_schedule,id'],
        ]);
        $loan = LendingLoan::findOrFail($id);
        abort_unless(DB::table('t_lending_loan_schedule')->where('id', $d['schedule_id'])->where('loan_id', $loan->id)->exists(), 422, 'That due is not on this loan.');
        DB::transaction(function () use ($d, $loan) {
            $from = (int) DB::table('t_lending_loan_payment')->where('id', $d['payment_id'])->value('loan_id');
            DB::table('t_lending_loan_payment')->where('id', $d['payment_id'])
                ->update(['loan_id' => $loan->id, 'schedule_id' => $d['schedule_id'], 'updated_at' => now()]);
            $this->resyncLoan($loan->id);
            if ($from && $from !== $loan->id) $this->resyncLoan($from);
        });
        return response()->json(['message' => 'Payment linked.', 'loan' => LendingLoan::with('schedules', 'payments')->find($id)]);
    }

    /** dues + paid + balance + status of a loan, from its payments in sequence:
        payments by date (oldest first) fill the dues in order (due #1 first) · each payment is tagged with the due it paid
        · a due's paid date = the date of the payment that completed it */
    public function resyncLoan(int $loanId): void
    {
        $pays = DB::table('t_lending_loan_payment')->where('loan_id', $loanId)->orderBy('payment_date')->orderBy('id')
            ->get(['id', 'amount', 'penalty_paid', 'payment_date']);
        $dues = DB::table('t_lending_loan_schedule')->where('loan_id', $loanId)->orderBy('due_no')->get()->values();

        $paid = []; $paidOn = [];
        foreach ($dues as $s) { $paid[$s->id] = 0.0; $paidOn[$s->id] = null; }
        $i = 0; $total = 0.0;
        foreach ($pays as $p) {
            $left = round((float) $p->amount - (float) $p->penalty_paid, 2);
            $total += $left;
            $first = null;
            while ($left > 0.004 && $i < count($dues)) {
                $s = $dues[$i];
                $need = round((float) $s->amount_due - $paid[$s->id], 2);
                if ($need <= 0.004) { $i++; continue; }
                $first ??= $s->id;
                $take = min($need, $left);
                $paid[$s->id] = round($paid[$s->id] + $take, 2);
                $left = round($left - $take, 2);
                if ($paid[$s->id] >= (float) $s->amount_due - 0.004) { $paidOn[$s->id] = $p->payment_date; $i++; }
            }
            // the payment points to the due it went to (extra after the last due → last due)
            $first ??= $dues->last()->id ?? null;
            DB::table('t_lending_loan_payment')->where('id', $p->id)->update(['schedule_id' => $first]);
        }

        foreach ($dues as $s) {
            $full = $paid[$s->id] >= (float) $s->amount_due - 0.01;
            DB::table('t_lending_loan_schedule')->where('id', $s->id)->update([
                'amount_paid' => $paid[$s->id], 'status' => $full ? 'paid' : 'unpaid',
                'paid_date' => $full ? $paidOn[$s->id] : null, 'updated_at' => now(),
            ]);
        }

        $loan = DB::table('t_lending_loan')->where('id', $loanId)->first();
        $balance = round(max(0, (float) $loan->total_payable - $total), 2);
        $set = ['total_paid' => round($total, 2), 'balance' => $balance, 'updated_at' => now()];
        if (in_array($loan->status, ['released', 'paid'], true)) $set['status'] = $balance <= 0.01 ? 'paid' : 'released';
        DB::table('t_lending_loan')->where('id', $loanId)->update($set);
    }

    /* PUT /lending/payments/{id}   fix a manual payment: { payment_date, or_number, remarks }
       the amount stays · the dues are filled again by date (resyncLoan), so a due's paid date follows the new date */
    public function updateLoanPayment(Request $request, int $id)
    {
        $d = $request->validate([
            'payment_date' => ['required', 'date'],
            'or_number' => ['nullable', 'string', 'max:50'], 'remarks' => ['nullable', 'string', 'max:255'],
        ]);
        $pay = DB::table('t_lending_loan_payment')->where('id', $id)->first();
        abort_unless($pay, 404, 'Payment not found.');
        if (($pay->source ?? null) === 'payroll') abort(422, 'This payment came from payroll. Change it in Payroll.');
        DB::transaction(function () use ($pay, $d) {
            DB::table('t_lending_loan_payment')->where('id', $pay->id)->update([
                'payment_date' => $d['payment_date'], 'or_number' => $d['or_number'] ?? null, 'remarks' => $d['remarks'] ?? null,
                'updated_at' => now(),
            ]);
            $this->resyncLoan((int) $pay->loan_id);
        });
        return response()->json(['message' => 'Payment updated.', 'loan' => LendingLoan::with('schedules', 'payments')->find($pay->loan_id)]);
    }

    public function payLoan(Request $request, int $id)
    {
        $d = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'], 'date' => ['nullable', 'date'],
            'or_number' => ['nullable', 'string', 'max:50'], 'remarks' => ['nullable', 'string', 'max:255'],
            'schedule_id' => ['nullable', 'integer'],                                  // per record: pay THIS due only
        ]);
        if (!empty($d['schedule_id'])) {
            $this->attempt(fn () => $this->payOneDue($id, (int) $d['schedule_id'], round((float) $d['amount'], 2), $d['date'] ?? LendingCalculator::today(),
                $this->me($request), $d['or_number'] ?? null, $d['remarks'] ?? null));
            return response()->json(['message' => 'Payment saved.', 'loan' => LendingLoan::with('schedules', 'payments')->find($id)]);
        }
        $this->attempt(fn () => $this->lending->pay(LendingLoan::findOrFail($id), (float) $d['amount'], $d['date'] ?? LendingCalculator::today(),
            'manual', null, $this->me($request), $d['or_number'] ?? null, $d['remarks'] ?? null));
        return response()->json(['message' => 'Payment saved.', 'loan' => LendingLoan::with('schedules', 'payments')->find($id)]);
    }

    /** pay ONE due of a released loan: its penalty first, then the due (no more than what is left of it) · the loan totals again */
    private function payOneDue(int $loanId, int $scheduleId, float $amount, $date, ?int $by, ?string $or, ?string $remarks): void
    {
        DB::transaction(function () use ($loanId, $scheduleId, $amount, $date, $by, $or, $remarks) {
            $loan = LendingLoan::query()->lockForUpdate()->findOrFail($loanId);
            if ($loan->status !== 'released') throw new \RuntimeException('Only a released loan can be paid.');
            $s = \App\Models\LendingLoanSchedule::query()->lockForUpdate()->where('loan_id', $loanId)->findOrFail($scheduleId);
            if ($s->status === 'paid') throw new \RuntimeException("Due #{$s->due_no} is already paid.");
            $penOwed = LendingCalculator::chargesPenalty($loan)                                       // employee borrower: no penalty
                ? max(0, round((float) $s->penalty - (float) \App\Models\LendingLoanPayment::query()->where('schedule_id', $s->id)->sum('penalty_paid'), 2)) : 0.0;
            $dueOwed = max(0, round((float) $s->amount_due - (float) $s->amount_paid, 2));
            if ($amount > $penOwed + $dueOwed + 0.004) throw new \RuntimeException('More than what is left on due #' . $s->due_no . ' (' . number_format($penOwed + $dueOwed, 2) . ').');
            $penPaid = min($amount, $penOwed);
            $duePaid = round($amount - $penPaid, 2);
            $day = \Carbon\CarbonImmutable::parse($date)->toDateString();
            $s->amount_paid = round((float) $s->amount_paid + $duePaid, 2);
            $s->status = $s->amount_paid + 0.004 >= (float) $s->amount_due ? 'paid' : ($s->amount_paid > 0.004 ? 'partial' : 'unpaid');
            if ($s->status === 'paid') $s->paid_date = $day;
            $s->save();
            // interest first, then principal (what is left of this due's interest)
            $intLeft = max(0, round((float) $s->interest_due - (float) \App\Models\LendingLoanPayment::query()->where('schedule_id', $s->id)->sum('interest_paid'), 2));
            $intPaid = round(min($duePaid, $intLeft), 2);
            \App\Models\LendingLoanPayment::create([
                'loan_id' => $loan->id, 'schedule_id' => $s->id, 'payment_date' => $day,
                'amount' => $duePaid, 'interest_paid' => $intPaid, 'principal_paid' => round($duePaid - $intPaid, 2), 'penalty_paid' => $penPaid, 'source' => 'manual',
                'or_number' => $or, 'remarks' => $remarks ?: "Due #{$s->due_no}", 'received_by' => $by,
            ]);
            $paid = round((float) $loan->payments()->sum('amount'), 2);
            $loan->update([
                'total_paid' => $paid, 'balance' => round((float) $loan->total_payable - $paid, 2),
                'status' => (float) $loan->total_payable - $paid <= 0.004 ? 'paid' : 'released',
            ]);
        });
    }

    /* DELETE /lending/payments/{id}   { confirm: "DELETE" }   a manual payment: its due gets the amount back (unpaid / partial), the loan totals again
       payroll deductions are removed from Payroll (undo the approval), not here */
    public function deleteLoanPayment(Request $request, int $id)
    {
        $request->validate(['confirm' => ['required', 'in:DELETE']], ['confirm.in' => 'Type DELETE to delete the payment.']);
        $loanId = null;
        $this->attempt(function () use ($id, &$loanId) {
            DB::transaction(function () use ($id, &$loanId) {
                $p = \App\Models\LendingLoanPayment::query()->lockForUpdate()->findOrFail($id);
                if ($p->source === 'payroll' || $p->payroll_item_id) throw new \RuntimeException('This payment came from payroll. Undo the payroll approval instead.');
                $loan = LendingLoan::query()->lockForUpdate()->findOrFail($p->loan_id);
                $loanId = $loan->id;
                if ($p->schedule_id && ($s = \App\Models\LendingLoanSchedule::query()->lockForUpdate()->find($p->schedule_id))) {
                    $s->amount_paid = max(0, round((float) $s->amount_paid - (float) $p->amount, 2));
                    $s->status = $s->amount_paid <= 0.004 ? 'unpaid' : ($s->amount_paid + 0.004 >= (float) $s->amount_due ? 'paid' : 'partial');
                    if ($s->status !== 'paid') $s->paid_date = null;
                    $s->save();
                }
                $p->delete();
                $paid = round((float) $loan->payments()->sum('amount'), 2);
                $balance = round((float) $loan->total_payable - $paid, 2);
                $loan->update(['total_paid' => $paid, 'balance' => $balance,
                    'status' => in_array($loan->status, ['paid', 'released'], true) ? ($balance <= 0.004 ? 'paid' : 'released') : $loan->status]);
            });
        });
        return response()->json(['message' => 'Payment deleted.', 'loan' => LendingLoan::with('schedules', 'payments')->find($loanId)]);
    }
}