<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LendingInvestment;
use App\Models\LendingLoan;
use App\Services\LendingCalculator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Lending → Cash-out → Deduction
 *   an investor's cash-out can have deductions: one of his loans (paid from the cash-out) or an amount with remarks
 *   pending until the investor is cashed out → then "apply": each loan deduction is posted as a loan payment
 *   (the investment shows the full cash-out, the loan gets the deducted part back → the investor receives the net)
 *
 *   GET    /lending/deductions                 pending deductions + total per investment
 *   GET    /lending/deductions/loans/{invId}   the investor's loans with a balance
 *   POST   /lending/deductions                 { investment_id, items: [{ loan_id?, amount, remarks? }] }
 *   DELETE /lending/deductions/{id}            remove a pending one
 *   POST   /lending/deductions/apply           { investment_ids: [..], date }  after the cash-out
 */
class LendingDeductionController extends Controller
{
    const T = 't_lending_cashout_deduction';

    public function __construct(private LendingCalculator $lending)
    {
    }

    private function ready(): void
    {
        abort_unless(Schema::hasTable(self::T), 422, 'Run php artisan migrate first (cash-out deductions table).');
    }

    private function by(Request $request): ?int
    {
        $u = $request->user();
        return $u ? ((int) ($u->employee_id ?? 0) ?: null) : null;
    }

    public function index(Request $request)
    {
        $this->ready();
        $rows = DB::table(self::T . ' as D')->leftJoin('t_lending_loan as L', 'L.id', '=', 'D.loan_id')
            ->where('D.status', 'pending')
            ->when($request->filled('investment_id'), fn ($q) => $q->where('D.investment_id', (int) $request->query('investment_id')))
            ->orderBy('D.id')
            ->get(['D.id', 'D.investment_id', 'D.loan_id', 'D.amount', 'D.remarks', 'D.created_at', 'L.reference_no', 'L.balance']);
        $byInv = $rows->groupBy('investment_id')->map(fn ($g) => round((float) $g->sum('amount'), 2));
        return response()->json(['rows' => $rows, 'by_investment' => $byInv, 'total' => round((float) $rows->sum('amount'), 2)]);
    }

    /** the investor's loans with a balance, each with its unpaid dues (oldest first) to tick */
    public function loans(int $investmentId)
    {
        $inv = LendingInvestment::findOrFail($investmentId);
        $loans = LendingLoan::query()->where('member_id', $inv->member_id)->where('status', 'released')->where('balance', '>', 0)
            ->orderBy('reference_no')->get(['id', 'reference_no', 'balance', 'amount_per_due', 'date_released']);
        $dues = DB::table('t_lending_loan_schedule')->whereIn('loan_id', $loans->pluck('id')->all() ?: [0])->where('status', '<>', 'paid')
            ->orderBy('due_no')->get(['id', 'loan_id', 'due_no', 'due_date', 'amount_due', 'amount_paid']);
        return response()->json($loans->map(fn ($l) => $l->toArray() + [
            'dues' => $dues->where('loan_id', $l->id)->map(fn ($d) => [
                'id' => $d->id, 'due_no' => $d->due_no, 'due_date' => $d->due_date,
                'amount' => round((float) $d->amount_due - (float) $d->amount_paid, 2),
            ])->values(),
        ]));
    }

    public function store(Request $request)
    {
        $this->ready();
        $d = $request->validate([
            'investment_id'   => ['required', 'integer', 'exists:t_lending_investment,id'],
            'items'           => ['required', 'array', 'min:1', 'max:30'],
            'items.*.loan_id' => ['nullable', 'integer', 'exists:t_lending_loan,id'],
            'items.*.amount'  => ['required', 'numeric', 'min:0.01'],
            'items.*.remarks' => ['nullable', 'string', 'max:255'],
        ], ['items.required' => 'Pick a loan or enter an amount.', 'items.*.amount.min' => 'Every deduction needs an amount.']);
        $inv = LendingInvestment::findOrFail($d['investment_id']);
        $now = now();
        DB::transaction(function () use ($d, $inv, $now, $request) {
            foreach ($d['items'] as $it) {
                $loanId = $it['loan_id'] ?? null;
                if ($loanId) {
                    $loan = LendingLoan::findOrFail($loanId);
                    abort_if((int) $loan->member_id !== (int) $inv->member_id, 422, "Loan {$loan->reference_no} is not this investor's.");
                    $pending = (float) DB::table(self::T)->where('loan_id', $loanId)->where('status', 'pending')->sum('amount');
                    abort_if($it['amount'] + $pending > (float) $loan->balance + 0.01, 422,
                        "Loan {$loan->reference_no}: more than its balance (" . number_format((float) $loan->balance - $pending, 2) . ' left).');
                } else {
                    abort_if(trim((string) ($it['remarks'] ?? '')) === '', 422, 'Add remarks to an amount that is not a loan.');
                }
                DB::table(self::T)->insert([
                    'investment_id' => $inv->id, 'member_id' => $inv->member_id, 'loan_id' => $loanId,
                    'amount' => round((float) $it['amount'], 2), 'remarks' => $it['remarks'] ?? null, 'status' => 'pending',
                    'created_by' => $this->by($request), 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        });
        return response()->json(['message' => count($d['items']) . ' deduction(s) saved.']);
    }

    /* PUT /lending/deductions/{id}   { amount, remarks }  change a pending one (loan: the dues ticked again · manual: amount / remarks) */
    public function update(Request $request, int $id)
    {
        $this->ready();
        $d = $request->validate(['amount' => ['required', 'numeric', 'min:0.01'], 'remarks' => ['nullable', 'string', 'max:255']]);
        $row = DB::table(self::T)->where('id', $id)->where('status', 'pending')->first();
        abort_unless($row, 404, 'Deduction not found or already applied.');
        if ($row->loan_id) {
            $loan = LendingLoan::findOrFail($row->loan_id);
            $others = (float) DB::table(self::T)->where('loan_id', $row->loan_id)->where('status', 'pending')->where('id', '<>', $id)->sum('amount');
            abort_if($d['amount'] + $others > (float) $loan->balance + 0.01, 422,
                "Loan {$loan->reference_no}: more than its balance (" . number_format((float) $loan->balance - $others, 2) . ' left).');
        } else {
            abort_if(trim((string) ($d['remarks'] ?? '')) === '', 422, 'Add remarks to an amount that is not a loan.');
        }
        DB::table(self::T)->where('id', $id)->update(['amount' => round((float) $d['amount'], 2), 'remarks' => $d['remarks'] ?? null, 'updated_at' => now()]);
        return response()->json(['message' => 'Deduction updated.']);
    }

    public function destroy(int $id)
    {
        $this->ready();
        $n = DB::table(self::T)->where('id', $id)->where('status', 'pending')->delete();
        abort_unless($n, 404, 'Deduction not found or already applied.');
        return response()->json(['message' => 'Deduction removed.']);
    }

    public function apply(Request $request)
    {
        $this->ready();
        $d = $request->validate(['investment_ids' => ['required', 'array', 'min:1'], 'investment_ids.*' => ['integer'], 'date' => ['nullable', 'date']]);
        $date = $d['date'] ?? LendingCalculator::today();
        $by = $this->by($request);
        $rows = DB::table(self::T)->whereIn('investment_id', $d['investment_ids'])->where('status', 'pending')->orderBy('id')->get();
        $posted = 0; $total = 0.0;
        try {
            DB::transaction(function () use ($rows, $date, $by, &$posted, &$total) {
                foreach ($rows as $r) {
                    if ($r->loan_id) {
                        $this->lending->pay(LendingLoan::findOrFail($r->loan_id), (float) $r->amount, $date, 'manual', null, $by, null,
                            trim('Cash-out deduction' . ($r->remarks ? ' · ' . $r->remarks : '')));
                        $posted++;
                    }
                    $total += (float) $r->amount;
                    DB::table(self::T)->where('id', $r->id)->update(['status' => 'applied', 'applied_at' => $date, 'updated_at' => now()]);
                }
            });
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }
        return response()->json(['message' => $rows->count() ? 'Deductions applied: ' . number_format($total, 2) . " ({$posted} loan payment(s))." : '', 'total' => round($total, 2)]);
    }
}