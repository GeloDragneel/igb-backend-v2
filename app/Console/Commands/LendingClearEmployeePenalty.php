<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * php artisan lending:clear-employee-penalty --dry   → shows what would change, changes nothing
 * php artisan lending:clear-employee-penalty --run   → backs up the 3 tables (bak_<stamp>_...) and fixes them
 *
 * Penalty is for OUTSIDE borrowers only. On loans of EMPLOYEE borrowers (member type employee):
 *   a payment that went to penalty → that money goes to its due instead (interest first, then principal)
 *   the due                        → paid again from what was paid (partial → paid when it is all paid)
 *   every penalty saved on a due   → 0
 *   the loan                       → paid / balance / status again
 * Outside borrowers are not touched. Nothing else is changed.
 */
class LendingClearEmployeePenalty extends Command
{
    protected $signature = 'lending:clear-employee-penalty {--dry} {--run}';
    protected $description = 'Remove penalties from loans of employee borrowers (the penalty money goes to the due)';

    public function handle(): int
    {
        if (!$this->option('dry') && !$this->option('run')) { $this->error('Use --dry (look) or --run (fix).'); return 1; }
        $run = (bool) $this->option('run');

        // loans of employee borrowers (no member type → a loan linked to an employee)
        $loans = DB::table('t_lending_loan as L')->leftJoin('m_lending_member as M', 'M.id', '=', 'L.member_id')
            ->where(fn ($q) => $q->where('M.member_type', 'employee')->orWhere(fn ($w) => $w->whereNull('M.member_type')->whereNotNull('L.employee_id')))
            ->where(fn ($q) => $q
                ->whereExists(fn ($e) => $e->from('t_lending_loan_schedule as S')->whereColumn('S.loan_id', 'L.id')->where('S.penalty', '>', 0))
                ->orWhereExists(fn ($e) => $e->from('t_lending_loan_payment as P')->whereColumn('P.loan_id', 'L.id')->where('P.penalty_paid', '>', 0)))
            ->orderBy('L.id')->get(['L.id', 'L.reference_no', 'M.name', 'M.member_type']);
        if ($loans->isEmpty()) { $this->info('No employee loan has a penalty. Nothing to do.'); return 0; }

        $rows = [];
        foreach ($loans as $l) {
            $pays = DB::table('t_lending_loan_payment')->where('loan_id', $l->id)->where('penalty_paid', '>', 0)->get();
            $dues = DB::table('t_lending_loan_schedule')->where('loan_id', $l->id)->where('penalty', '>', 0)->get();
            foreach ($dues as $d) $rows[] = [$l->reference_no, $l->name, "due #{$d->due_no}", 'penalty ' . number_format((float) $d->penalty, 2) . ' → 0'];
            foreach ($pays as $p) $rows[] = [$l->reference_no, $l->name, "payment {$p->payment_date}", 'penalty paid ' . number_format((float) $p->penalty_paid, 2) . ' → goes to the due'];
        }
        $this->table(['Loan', 'Borrower', 'What', 'Change'], $rows);
        if (!$run) { $this->info('Dry run: nothing changed. Run with --run to fix.'); return 0; }

        $stamp = now()->format('YmdHis');
        foreach (['t_lending_loan', 't_lending_loan_schedule', 't_lending_loan_payment'] as $t) DB::statement("CREATE TABLE bak_{$stamp}_{$t} AS SELECT * FROM {$t}");
        $this->info("Backup: bak_{$stamp}_t_lending_loan, _schedule, _payment");

        DB::transaction(function () use ($loans) {
            foreach ($loans as $l) {
                // 1) penalty money → its due (interest first, then principal)
                foreach (DB::table('t_lending_loan_payment')->where('loan_id', $l->id)->where('penalty_paid', '>', 0)->orderBy('id')->get() as $p) {
                    $pen = round((float) $p->penalty_paid, 2);
                    $s = $p->schedule_id ? DB::table('t_lending_loan_schedule')->where('id', $p->schedule_id)->first() : null;
                    if (!$s) continue;                                              // no due to put it on → left as it is
                    $move = round(min($pen, max(0, (float) $s->amount_due - (float) $s->amount_paid)), 2);
                    if ($move <= 0) continue;
                    $intLeft = max(0, round((float) $s->interest_due - (float) DB::table('t_lending_loan_payment')->where('schedule_id', $s->id)->sum('interest_paid'), 2));
                    $int = round(min($move, $intLeft), 2);
                    DB::table('t_lending_loan_payment')->where('id', $p->id)->update([
                        'amount' => round((float) $p->amount + $move, 2), 'interest_paid' => round((float) $p->interest_paid + $int, 2),
                        'principal_paid' => round((float) $p->principal_paid + $move - $int, 2), 'penalty_paid' => round($pen - $move, 2), 'updated_at' => now(),
                    ]);
                    $paid = round((float) $s->amount_paid + $move, 2);
                    $status = $paid + 0.004 >= (float) $s->amount_due ? 'paid' : ($paid > 0.004 ? 'partial' : 'unpaid');
                    DB::table('t_lending_loan_schedule')->where('id', $s->id)->update(['amount_paid' => $paid, 'status' => $status,
                        'paid_date' => $status === 'paid' ? ($s->paid_date ?: $p->payment_date) : $s->paid_date, 'updated_at' => now()]);
                }
                // 2) no penalty on any due
                DB::table('t_lending_loan_schedule')->where('loan_id', $l->id)->where('penalty', '>', 0)->update(['penalty' => 0, 'updated_at' => now()]);
                // 3) the loan totals again
                $loan = DB::table('t_lending_loan')->where('id', $l->id)->first();
                $paidAll = round((float) DB::table('t_lending_loan_payment')->where('loan_id', $l->id)->sum('amount'), 2);
                $bal = round((float) $loan->total_payable - $paidAll, 2);
                DB::table('t_lending_loan')->where('id', $l->id)->update(['total_paid' => $paidAll, 'balance' => $bal,
                    'status' => $loan->status === 'released' && $bal <= 0.004 ? 'paid' : $loan->status, 'updated_at' => now()]);
            }
        });
        $this->info('Done. ' . count($loans) . ' loan(s) fixed.');
        return 0;
    }
}
