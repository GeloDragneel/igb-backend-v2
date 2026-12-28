<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * php artisan lending:fix-partial --dry   → shows what would change, changes nothing
 * php artisan lending:fix-partial --run   → backs up the 3 tables (bak_<stamp>_...) and fixes them
 *
 * A due marked PAID but paid LESS than its principal + interest (from the Excel) is really a PARTIAL payment:
 *   amount due  → principal + interest (the rest is still owed)
 *   status      → partial (nothing paid → unpaid)
 *   its payment → interest first, then principal (payments of 0.00 are removed)
 *   the loan    → payable / paid / balance / status again from its dues and payments
 * A loan whose short and over payments cancel out (e.g. 800 + 760 for 780 + 780) is left as it is.
 */
class LendingFixPartial extends Command
{
    protected $signature = 'lending:fix-partial {--dry} {--run}';
    protected $description = 'Paid dues that were paid less than principal + interest → partial, still owed';

    public function handle(): int
    {
        if (!$this->option('dry') && !$this->option('run')) { $this->error('Use --dry (look) or --run (fix).'); return 1; }
        $run = (bool) $this->option('run');

        $dues = DB::table('t_lending_loan_schedule as S')->join('t_lending_loan as L', 'L.id', '=', 'S.loan_id')
            ->where('S.status', 'paid')->orderBy('L.id')->orderBy('S.due_no')
            ->get(['S.*', 'L.reference_no']);
        $byLoan = [];
        foreach ($dues as $d) {
            $full = round((float) $d->principal_due + (float) $d->interest_due, 2);
            $diff = round($full - (float) $d->amount_due, 2);
            if (abs($diff) > 0.05) $byLoan[$d->loan_id][] = $d;
        }
        $fix = [];
        foreach ($byLoan as $loanId => $list) {
            $net = round(array_sum(array_map(fn ($d) => (float) $d->principal_due + (float) $d->interest_due - (float) $d->amount_due, $list)), 2);
            if (abs($net) <= 0.05) { $this->line("skip {$list[0]->reference_no}: short and over payments cancel out"); continue; }
            foreach ($list as $d) if ((float) $d->amount_paid + 0.004 < (float) $d->principal_due + (float) $d->interest_due) $fix[$loanId][] = $d;
        }
        if (!$fix) { $this->info('Nothing to fix.'); return 0; }

        $rows = [];
        $still = 0;
        foreach ($fix as $list) foreach ($list as $d) {
            $full = round((float) $d->principal_due + (float) $d->interest_due, 2);
            $paid = round((float) $d->amount_paid, 2);
            $still += $full - $paid;
            $rows[] = [$d->reference_no, $d->due_no, number_format($full, 2), number_format($paid, 2), number_format($full - $paid, 2), $paid > 0.004 ? 'partial' : 'unpaid'];
        }
        $this->table(['Loan', 'Due', 'Principal + interest', 'Paid', 'Still owed', 'New status'], $rows);
        $this->info(count($rows) . ' due(s) · still owed ' . number_format($still, 2));
        if (!$run) { $this->comment('Dry run: nothing changed. Run with --run to fix.'); return 0; }

        $stamp = now()->format('YmdHis');
        foreach (['t_lending_loan', 't_lending_loan_schedule', 't_lending_loan_payment'] as $t) {
            DB::statement("CREATE TABLE bak_{$stamp}_{$t} AS SELECT * FROM {$t}");
        }
        DB::transaction(function () use ($fix) {
            foreach ($fix as $loanId => $list) {
                foreach ($list as $d) {
                    $full = round((float) $d->principal_due + (float) $d->interest_due, 2);
                    $paid = round((float) $d->amount_paid, 2);
                    DB::table('t_lending_loan_schedule')->where('id', $d->id)->update([
                        'amount_due' => $full, 'status' => $paid > 0.004 ? 'partial' : 'unpaid',
                        'paid_date' => $paid > 0.004 ? $d->paid_date : null,
                    ]);
                    foreach (DB::table('t_lending_loan_payment')->where('schedule_id', $d->id)->get() as $p) {
                        $amt = round((float) $p->amount, 2);
                        if ($amt <= 0.004) { DB::table('t_lending_loan_payment')->where('id', $p->id)->delete(); continue; }
                        $int = round(min((float) $d->interest_due, $amt), 2);        // interest first, then principal
                        DB::table('t_lending_loan_payment')->where('id', $p->id)->update(['interest_paid' => $int, 'principal_paid' => round($amt - $int, 2)]);
                    }
                }
                $payable = round((float) DB::table('t_lending_loan_schedule')->where('loan_id', $loanId)->sum('amount_due'), 2);
                $paidAll = round((float) DB::table('t_lending_loan_payment')->where('loan_id', $loanId)->sum('amount'), 2);
                $balance = round(max(0, $payable - $paidAll), 2);
                $interest = round((float) DB::table('t_lending_loan_schedule')->where('loan_id', $loanId)->sum('interest_due'), 2);
                DB::table('t_lending_loan')->where('id', $loanId)->update([
                    'total_payable' => $payable, 'total_interest' => $interest, 'total_paid' => $paidAll, 'balance' => $balance,
                    'status' => $balance <= 0.01 ? 'paid' : 'released',
                ]);
            }
        });
        $this->info("Fixed. Backup tables: bak_{$stamp}_t_lending_loan, bak_{$stamp}_t_lending_loan_schedule, bak_{$stamp}_t_lending_loan_payment");
        return 0;
    }
}
