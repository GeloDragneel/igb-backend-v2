<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lending: clear everything and load again from the Excel (data: lending_data.json next to artisan)
 *   php artisan lending:reload --dry   → does everything, shows the totals, then UNDOES it (nothing changes)
 *   php artisan lending:reload --run   → backup tables bak_YmdHis_* first, then clears and loads for real
 */
class LendingReload extends Command
{
    protected $signature = 'lending:reload {--dry} {--run}';
    protected $description = 'Clear Lending and load it again from lending_data.json';

    public function handle(): int
    {
        if (!$this->option('dry') && !$this->option('run')) { $this->line('Use: php artisan lending:reload --dry   or   --run'); return 1; }
        $mode = $this->option('run') ? '--run' : '--dry';


        $data = json_decode(file_get_contents(base_path('lending_data.json')), true);
        if (!$data) { $this->line("lending_data.json not found or not valid."); return 1; }

        $T_MEMBER = 'm_lending_member'; $T_LOAN = 't_lending_loan'; $T_SCHED = 't_lending_loan_schedule';
        $T_PAY = 't_lending_loan_payment'; $T_INV = 't_lending_investment'; $T_TXN = 't_lending_investment_txn';
        $tables = [$T_PAY, $T_SCHED, $T_LOAN, $T_TXN, $T_INV, $T_MEMBER];     // delete order (children first)
        foreach ($tables as $t) if (!Schema::hasTable($t)) { $this->line("Table {$t} not found."); return 1; }

        $cols = [];
        foreach ($tables as $t) $cols[$t] = array_flip(Schema::getColumnListing($t));
        /** insert only the columns the table has → id */
        $ins = function (string $t, array $row) use ($cols): int {
            $now = now();
            $row += ['created_at' => $now, 'updated_at' => $now];
            return (int) DB::table($t)->insertGetId(array_intersect_key($row, $cols[$t]));
        };
        $norm = fn ($s) => preg_replace('/[^A-Z ]/', '', strtoupper(strtr((string) $s, ['ñ' => 'n', 'Ñ' => 'N', 'é' => 'e', 'á' => 'a', 'í' => 'i', 'ó' => 'o', 'ú' => 'u'])));

        // ---------- backup (--run only; CREATE TABLE commits, so it is done before the transaction) ----------
        if ($mode === '--run') {
            $stamp = now('Asia/Manila')->format('Ymd_His');
            foreach ($tables as $t) {
                DB::statement("CREATE TABLE `bak_{$stamp}_{$t}` AS SELECT * FROM `{$t}`");
                $this->line("backup bak_{$stamp}_{$t}: " . DB::table("bak_{$stamp}_{$t}")->count() . " row(s)");
            }
        }

        // settings
        $loanSet = DB::table('m_lending_setting')->where('applies_to', 'loan')->where('is_active', 1)->orderByDesc('is_default')->first();
        $invSet = DB::table('m_lending_setting')->where('applies_to', 'investment')->where('is_active', 1)->orderByDesc('is_default')->first();
        $oldInvRef = DB::table($T_INV)->orderBy('id')->value('reference_no');
        $invPrefix = $oldInvRef && preg_match('/^(.*?)(\d+)$/', $oldInvRef, $m) ? $m[1] : 'INV-';
        $invWidth = $oldInvRef && isset($m[2]) ? strlen($m[2]) : 4;

        // employees by "LAST FIRST-WORD"
        $emp = [];
        foreach (DB::table('m_employee')->get(['id', 'last_name', 'first_name']) as $e) {
            $emp[$norm($e->last_name) . '|' . strtok($norm($e->first_name), ' ')] = (int) $e->id;
        }

        DB::beginTransaction();
        try {
            foreach ($tables as $t) DB::table($t)->delete();

            // ---------- members ----------
            $mid = []; $memEmp = []; $linked = 0;
            foreach ($data['members'] as $m) {
                [$last, $first] = array_map('trim', explode(',', $m['name'] . ',', 2));
                $empId = $emp[$norm($last) . '|' . strtok($norm(rtrim($first, ',')), ' ')] ?? null;
                if ($empId && in_array($empId, $memEmp, true)) $empId = null;          // one member per employee
                if ($empId) $linked++;
                $mid[$m['code']] = $ins($T_MEMBER, [
                    'member_type' => $empId ? 'employee' : 'outside', 'employee_id' => $empId, 'code' => mb_substr($m['code'], 0, 10),
                    'name' => $m['name'], 'contact_no' => $m['contact_no'], 'email' => $m['email'], 'address' => $m['address'], 'is_active' => 1,
                ]);
                $memEmp[$m['code']] = $empId;
            }

            // ---------- loans · dues · payments ----------
            $nLoan = $nDue = $nPay = 0; $lent = $collected = 0.0;
            foreach ($data['loans'] as $l) {
                $dues = $l['dues'];
                // a due number used twice in the sheet (e.g. an advance payment row) → number the dues 1..n in sheet order
                if (count(array_unique(array_column($dues, 'due_no'))) !== count($dues)) {
                    foreach ($dues as $i => &$dd) $dd['due_no'] = $i + 1;
                    unset($dd);
                }
                // a PAID due paid LESS than principal + interest = PARTIAL: still owed (amount due = principal + interest)
                //   (a loan whose short and over payments cancel out, e.g. 800 + 760 for 780 + 780, is kept as the sheet has it)
                $net = 0.0;
                foreach ($dues as $d) if ($d['paid']) $net += $d['principal'] + $d['interest'] - $d['amount'];
                foreach ($dues as &$dd) {
                    $full = round($dd['principal'] + $dd['interest'], 2);
                    $dd['paid_amount'] = $dd['paid'] ? $dd['amount'] : 0;
                    $dd['state'] = $dd['paid'] ? 'paid' : 'unpaid';
                    if ($dd['paid'] && abs($net) > 0.05 && $dd['amount'] + 0.004 < $full) {
                        $dd['amount'] = $full;
                        $dd['state'] = $dd['paid_amount'] > 0.004 ? 'partial' : 'unpaid';
                    }
                }
                unset($dd);
                $payable = round(array_sum(array_column($dues, 'amount')), 2);
                $interest = round(array_sum(array_column($dues, 'interest')), 2);
                $paid = round(array_sum(array_column($dues, 'paid_amount')), 2);
                $balance = round(max(0, $payable - $paid), 2);
                $empId = $memEmp[$l['member']] ?? null;
                // no collection method in the sheet → employee = Salary Deduction (payroll), outside member = OTC
                $l['collection_method'] = $l['collection_method'] ?? ($empId ? 'Salary Deduction' : 'OTC');
                $payroll = $empId && $l['collection_method'] === 'Salary Deduction';
                $loanId = $ins($T_LOAN, [
                    'reference_no' => $l['reference_no'], 'member_id' => $mid[$l['member']], 'employee_id' => $empId,
                    'lending_setting_id' => $loanSet->id ?? null, 'principal' => $l['principal'],
                    'interest_type' => 'flat', 'interest_rate' => $l['interest_rate'] ?? ($loanSet->interest_rate ?? 0), 'fixed_interest' => 0,
                    'penalty_rate_per_day' => $loanSet->penalty_rate_per_day ?? 0.001667,
                    'term_months' => count($dues), 'dues' => count($dues), 'due_frequency' => $l['due_frequency'],
                    'deduction_mode' => $payroll ? 'payroll' : 'manual', 'collection_method' => $l['collection_method'],
                    'date_released' => $l['date_released'], 'first_due_date' => $dues[0]['due_date'] ?? null, 'maturity_date' => end($dues)['due_date'] ?? null,
                    'amount_per_due' => $dues[0]['amount'] ?? 0, 'total_interest' => $interest, 'total_payable' => $payable,
                    'total_paid' => $paid, 'balance' => $balance, 'status' => $balance <= 0.01 ? 'paid' : 'released',
                    'purpose' => $l['purpose'], 'co_maker' => $l['co_maker'], 'approved_at' => $l['date_released'],
                ]);
                $nLoan++; $lent += $l['principal'];
                foreach ($dues as $d) {
                    $sid = $ins($T_SCHED, [
                        'loan_id' => $loanId, 'due_no' => $d['due_no'], 'due_date' => $d['due_date'],
                        'principal_due' => $d['principal'], 'interest_due' => $d['interest'], 'amount_due' => $d['amount'],
                        'amount_paid' => $d['paid_amount'], 'penalty' => 0, 'status' => $d['state'],
                        'paid_date' => $d['paid_amount'] > 0.004 ? $d['pay_date'] : null,
                    ]);
                    $nDue++;
                    if ($d['paid_amount'] <= 0.004) continue;
                    $intPaid = round(min($d['interest'], $d['paid_amount']), 2);           // interest first, then principal
                    $ins($T_PAY, [
                        'loan_id' => $loanId, 'schedule_id' => $sid, 'payment_date' => $d['pay_date'], 'amount' => $d['paid_amount'],
                        'principal_paid' => round($d['paid_amount'] - $intPaid, 2), 'interest_paid' => $intPaid, 'penalty_paid' => 0,
                        'payment_type' => 'Regular Monthly Dues', 'or_number' => $d['ar'], 'source' => 'manual',
                        'remarks' => "Excel · Payment #{$d['due_no']}",
                    ]);
                    $nPay++; $collected += $d['paid_amount'];
                }
            }

            // ---------- investments: one per investor, first capital = deposit, the rest = top-ups ----------
            $byMember = [];
            foreach ($data['capital'] as $c) $byMember[$c['member']][] = $c;
            uasort($byMember, fn ($a, $b) => strcmp(min(array_column($a, 'date')), min(array_column($b, 'date'))));
            $nInv = $nTxn = 0; $invested = 0.0; $seq = 0;
            foreach ($byMember as $code => $rows) {
                usort($rows, fn ($a, $b) => strcmp($a['date'], $b['date']));
                $total = round(array_sum(array_column($rows, 'amount')), 2);
                $invId = $ins($T_INV, [
                    'reference_no' => $invPrefix . str_pad((string) ++$seq, $invWidth, '0', STR_PAD_LEFT), 'member_id' => $mid[$code],
                    'lending_setting_id' => $invSet->id ?? null, 'date_invested' => $rows[0]['date'],
                    'interest_type' => $invSet->interest_type ?? 'per_month', 'interest_rate' => $invSet->interest_rate ?? 0,
                    'fixed_interest' => $invSet->fixed_interest ?? 0, 'lock_in_days' => $invSet->lock_in_days ?? 0,
                    'principal_balance' => $total, 'interest_balance' => 0, 'total_invested' => $total,
                    'total_interest_earned' => 0, 'total_cashed_out' => 0, 'last_accrual_date' => end($rows)['date'], 'status' => 'active',
                ]);
                $nInv++; $invested += $total;
                $run = 0.0;
                foreach ($rows as $i => $c) {
                    $run = round($run + $c['amount'], 2);
                    $ins($T_TXN, [
                        'investment_id' => $invId, 'txn_type' => $i === 0 ? 'deposit' : 'top_up', 'txn_date' => $c['date'], 'amount' => $c['amount'],
                        'days' => null, 'principal_after' => $run, 'interest_after' => 0, 'remarks' => $c['type'],
                    ]);
                    $nTxn++;
                }
            }

            echo sprintf("members %d (%d linked to an employee) · loans %d · dues %d · payments %d · investments %d (%d deposits / top-ups)\n",
                count($mid), $linked, $nLoan, $nDue, $nPay, $nInv, $nTxn);
            echo sprintf("total lent %s · collected %s · invested %s\n", number_format($lent, 2), number_format($collected, 2), number_format($invested, 2));

            if ($mode === '--dry') { DB::rollBack(); $this->line("DRY RUN: nothing was changed."); }
            else { DB::commit(); $this->line("DONE: Lending cleared and loaded again."); }
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->line("STOPPED, nothing was changed: " . $e->getMessage() . "");
            return 1;
        }

        return 0;
    }
}
