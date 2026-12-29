<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/* =========================================================================
   PRINT  (old pages/Print/ReportPHP/merge.php — OpenTBS + ReportTemplate/*.xlsx)
   Extends ReportController so every print uses the SAME numbers as the report on screen.

   GET /api/print/vat-summary?filter_type=DM&from=2026-07&to=2026-09&account_code=0&branch=all&paid1=0&paid2=0
       → EBIR-{UserID}.xlsx   (old Print on 2550-M/Q Summary: print_ebir.php + merge.php + EBIR.xlsx)

   POST /api/print/income-tax-summary            { from, to, branch, rows: [{ k, c: [data1 … data16] }] }  → { token }
   GET  /api/print/income-tax-summary/{token}    → IncomeStatement-{Username}.xlsx
       (old Income Statement Print: rows of the table on screen → tbl2_income_statement_report → merge.php + IncomeStatement.xlsx;
        the rows are kept for 10 minutes in the cache instead of a table)

   GET /api/print/esub?type=P&from=2026-07&to=2026-09&format=xlsx      (type = P | S | 1601EQ_IT | 1601EQ_VT | 1601EQ_PE)
   GET /api/print/esub?type=1604E&year=2026&format=pdf
       → PurchasesSummary / SalesSummary / Report1601EQ / Report1604E -{UserID}.xlsx, or the same as PDF (shown inline)
         (old E-Sub Report Print: PurchaseSummary.php, Sales_summary.php, Report1601EQ.php, Report1604E.php)

   Templates: put your old ReportTemplate files in  resources/report-templates/  (e.g. EBIR.xlsx).
   If the template is there, it is filled like OpenTBS did (the row with [b.data1] … [b.data15] repeats per row).
   If not, a clean sheet with the same rows is made.
   ========================================================================= */
class PrintController extends ReportController
{
    /* GET /api/print/vat-summary */
    public function vatSummaryPrint(Request $request)
    {
        $d = $request->validate([
            'filter_type'  => ['required', 'in:DM,DR'],
            'from'         => ['required', 'string', 'max:10'],
            'to'           => ['required', 'string', 'max:10'],
            'account_code' => ['nullable', 'string', 'max:20'],
            'branch'       => ['nullable', 'string', 'max:20'],
            'paid1'        => ['nullable', 'numeric'],     // "1ST MONTH" typed on the page
            'paid2'        => ['nullable', 'numeric'],     // "2ND MONTH" typed on the page
            'range'        => ['nullable', 'string', 'max:60'],
        ]);

        // same numbers as the screen
        $v = $this->vatSummary($request)->getData(true);      // ReportController::vatSummary – same numbers as the screen
        $months = $v['months'];
        $MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        $mLabel = fn ($ym) => $MON[(int) substr($ym, 5, 2) - 1] . ' ' . substr($ym, 0, 4);

        $paid1 = round((float) ($d['paid1'] ?? $v['less']['first']), 2);
        $paid2 = round((float) ($d['paid2'] ?? $v['less']['second']), 2);
        $vt2307 = round((float) $v['less']['vt2307'], 2);
        $payable = round((float) $v['due']['total'] - ($paid1 + $paid2 + $vt2307), 2);

        /* ---------- the rows (old tbl2_ebir_report: Tag, SummaryData, Data_1 … Data_13) ---------- */
        $rows = [];
        $kind = [];                                     // head | row | sub | grand | less
        $put = function (array $row, string $k = 'row') use (&$rows, &$kind) { $rows[] = $row; $kind[] = $k; };
        $line = fn (string $tag, string $label, array $r) => array_merge([$tag, $label], array_map(fn ($m) => (float) ($r['values'][$m] ?? 0), $months), [(float) $r['total']]);
        $blank = array_fill(0, count($months), '');

        $put(array_merge(['Tag', 'Summary Data'], array_map($mLabel, $months), ['Total']), 'head');
        foreach ([['Sales', 'sales'], ['Purchases', 'purchases'], ['Expenses', 'expenses']] as [$tag, $key]) {
            foreach ($v[$key]['rows'] as $r) $put($line($tag, $r['label'], $r));
            $put($line($tag, 'Total', $v[$key]['total']), 'sub');
        }
        $put($line('Total Purchases/Expenses', '', $v['purch_exp']), 'sub');
        $put($line('Net Total', '', $v['net']), 'grand');
        $put($line('Output VAT', '', $v['output']));
        $put($line('Input VAT', '', $v['input']));
        $put($line('VAT Due', '', $v['due']), 'sub');
        $put(array_merge(['Less : Tax Paid', '1ST MONTH'], $blank, [$paid1]), 'less');
        $put(array_merge(['', '2ND MONTH'], $blank, [$paid2]), 'less');
        $put(array_merge(['', '2307 (VT)'], $blank, [$vt2307]), 'less');
        $put(array_merge(['TOTAL VAT PAYABLE/EXCESS', ''], $blank, [$payable]), 'grand');

        $file = 'EBIR-' . ($this->addedByFor($request) ?? 'report') . '.xlsx';     // old: EBIR-{UserID}.xlsx
        $template = $this->template('EBIR.xlsx');

        $ss = is_file($template)
            ? $this->ebirFromTemplate($template, $rows)
            : $this->ebirSheet($rows, $kind, $v['company'] ?? [], $d['range'] ?? ($months ? $mLabel($months[0]) . ' - ' . $mLabel(end($months)) : ''));

        $tmp = tempnam(sys_get_temp_dir(), 'ebir');
        (new Xlsx($ss))->save($tmp);
        $ss->disconnectWorksheets();

        return response()->download($tmp, $file, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /** resources/report-templates/{name} (old ../ReportTemplate/{name}) */
    private function template(string $name): string
    {
        return resource_path('report-templates/' . basename($name));
    }

    /** old OpenTBS MergeBlock('b'): repeat the row that has [b.data1] … for every row */
    private function ebirFromTemplate(string $template, array $rows): Spreadsheet
    {
        $ss = IOFactory::load($template);
        $sh = $ss->getSheet(0);                                         // OPENTBS_SELECT_SHEET, 1

        // find the block row and which column holds data1 … data15
        $blockRow = null;
        $colOf = [];
        foreach ($sh->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                if (preg_match('/\[b\.data(\d+)[^\]]*\]/i', (string) $cell->getValue(), $m)) {
                    $blockRow ??= $row->getRowIndex();
                    if ($row->getRowIndex() === $blockRow) $colOf[(int) $m[1]] = $cell->getColumn();
                }
            }
            if ($blockRow) break;
        }
        if (!$blockRow) return $ss;                                    // no block in the template: leave as is

        if (count($rows) > 1) $sh->insertNewRowBefore($blockRow + 1, count($rows) - 1);   // copies the block row's style
        foreach ($rows as $i => $data) {
            $r = $blockRow + $i;
            foreach ($colOf as $n => $col) {
                $val = $data[$n - 1] ?? '';
                if (is_float($val) || is_int($val)) $sh->setCellValue("{$col}{$r}", $val);
                else $sh->setCellValueExplicit("{$col}{$r}", (string) $val, DataType::TYPE_STRING);
            }
        }
        return $ss;
    }

    /** no template: same layout, built here */
    private function ebirSheet(array $rows, array $kind, array $company, string $range): Spreadsheet
    {
        $ss = new Spreadsheet();
        $sh = $ss->getActiveSheet();
        $sh->setTitle('2550-MQ Summary');
        $nCols = max(array_map('count', $rows));
        $last = Coordinate::stringFromColumnIndex($nCols);

        $r = 1;
        foreach ([$company['name'] ?? '', $company['tin'] ?? '', $company['address'] ?? '', '2550-M/Q Summary', $range ? "From {$range}" : ''] as $i => $t) {
            $sh->setCellValueExplicit("A{$r}", (string) $t, DataType::TYPE_STRING);
            $sh->mergeCells("A{$r}:{$last}{$r}");
            $sh->getStyle("A{$r}")->getAlignment()->setHorizontal('center');
            if ($i === 0 || $i === 3) $sh->getStyle("A{$r}")->getFont()->setBold(true)->setSize($i === 0 ? 14 : 12);
            $r++;
        }
        $r++;

        $firstData = null;
        foreach ($rows as $i => $data) {
            foreach ($data as $c => $val) {
                $cell = Coordinate::stringFromColumnIndex($c + 1) . $r;
                if (is_float($val) || is_int($val)) $sh->setCellValue($cell, $val);
                else $sh->setCellValueExplicit($cell, (string) $val, DataType::TYPE_STRING);
            }
            $rr = "A{$r}:{$last}{$r}";
            if ($kind[$i] === 'head') {
                $sh->getStyle($rr)->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D4ED8']],
                ]);
                $sh->getStyle("C{$r}:{$last}{$r}")->getAlignment()->setHorizontal('right');
                $firstData = $r + 1;
            } elseif ($kind[$i] === 'sub') {
                $sh->getStyle($rr)->getFont()->setBold(true);
                $sh->getStyle($rr)->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN);
            } elseif ($kind[$i] === 'grand') {
                $sh->getStyle($rr)->applyFromArray([
                    'font'    => ['bold' => true],
                    'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF2FF']],
                    'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN], 'bottom' => ['borderStyle' => Border::BORDER_DOUBLE]],
                ]);
            } elseif ($kind[$i] === 'less') {
                $sh->getStyle("B{$r}")->getAlignment()->setHorizontal('right');
            }
            $r++;
        }
        $sh->getStyle("C{$firstData}:{$last}" . ($r - 1))->getNumberFormat()->setFormatCode('#,##0.00;(#,##0.00)');
        $sh->getStyle("A" . ($firstData - 1) . ":{$last}" . ($r - 1))->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
        for ($c = 1; $c <= $nCols; $c++) $sh->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setAutoSize(true);
        $sh->freezePane('C' . $firstData);
        $sh->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        return $ss;
    }

    /* ======================= Income Tax Summary print (old Income Statement → Print) ======================= */
    private const ITS_KINDS = ['head', 'sec', 'row', 'sum', 'bold', 'line', 'grand'];

    /* POST /api/print/income-tax-summary — the rows on screen (with adjustments), like old ajax/print_income_statement.php */
    public function incomeTaxSummaryPrepare(Request $request)
    {
        $d = $request->validate([
            'from'     => ['required', 'date_format:Y-m'],
            'to'       => ['required', 'date_format:Y-m'],
            'branch'   => ['nullable', 'string', 'max:20'],
            'range'    => ['nullable', 'string', 'max:60'],
            'rows'     => ['required', 'array', 'min:1', 'max:2000'],
            'rows.*.k' => ['nullable', 'in:' . implode(',', self::ITS_KINDS)],
            'rows.*.c' => ['required', 'array', 'max:16'],               // data1 … data16
        ]);

        $rows = array_map(fn ($r) => [
            'k' => $r['k'] ?? 'row',
            'c' => array_map(fn ($v) => is_int($v) || is_float($v) ? (float) $v : mb_substr((string) ($v ?? ''), 0, 250), array_values($r['c'])),
        ], $d['rows']);

        $token = Str::random(32);
        Cache::put($this->itsKey($request, $token), [
            'rows'   => $rows,
            'from'   => $d['from'],
            'to'     => $d['to'],
            'branch' => $d['branch'] ?? 'all',
            'range'  => $d['range'] ?? '',
        ], now()->addMinutes(10));

        return response()->json(['token' => $token]);
    }

    /* GET /api/print/income-tax-summary/{token} — old merge.php with IncomeStatement.xlsx (block b = data1 … data16) */
    public function incomeTaxSummaryPrint(Request $request, string $token)
    {
        $saved = Cache::pull($this->itsKey($request, $token));
        abort_if(!$saved, 404, 'This print has expired. Press Print again.');

        [, $account] = $this->journalScope($request, $saved['branch']);
        $h = $this->companyHeader($account) ?? [];
        $company = ['name' => $h['trade_name'] ?? '', 'tin' => $h['tin'] ?? '', 'address' => $h['address'] ?? ''];
        $range = $saved['range'] ?: $this->esPeriodText($saved['from'], $saved['to']);

        $template = $this->template('IncomeStatement.xlsx');
        if (is_file($template)) {
            $master = [
                'ClientName' => $company['name'], 'TradeName' => $company['name'], 'TIN' => $company['tin'],
                'Address' => $company['address'], 'MainBranch' => strtoupper((string) ($account->branch_type ?? '')),
                'RDateRange' => $range, 'Date' => $range, 'LastDate' => $range,
            ];
            $ss = $this->fillTemplate($template, ['m' => $master], array_column($saved['rows'], 'c'));
        } else {
            $ss = $this->itsSheet($saved['rows'], $company, $range);
        }

        $user = $request->user();
        $who = $user?->username ?? $user?->user_name ?? $this->addedByFor($request) ?? 'report';
        $xlsx = $this->tempFile('xlsx');
        (new Xlsx($ss))->save($xlsx);
        $ss->disconnectWorksheets();

        return response()->download($xlsx, "IncomeStatement-{$who}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    private function itsKey(Request $request, string $token): string
    {
        $u = $request->user();
        return 'print:its:' . ($u ? class_basename($u) . ':' . $u->getKey() : 'guest') . ':' . preg_replace('/\W/', '', $token);
    }

    /** no template: the statement as on screen */
    private function itsSheet(array $rows, array $company, string $range): Spreadsheet
    {
        $ss = new Spreadsheet();
        $sh = $ss->getActiveSheet();
        $sh->setTitle('Income Tax Summary');
        $nCols = max(array_map(fn ($r) => count($r['c']), $rows));
        $last = Coordinate::stringFromColumnIndex($nCols);

        $r = 1;
        foreach ([$company['name'], $company['tin'] ? 'TIN : ' . $company['tin'] : '', 'Income Tax Summary', $range ? 'Date : ' . $range : ''] as $i => $t) {
            $sh->setCellValueExplicit("A{$r}", (string) $t, DataType::TYPE_STRING);
            $sh->mergeCells("A{$r}:{$last}{$r}");
            $sh->getStyle("A{$r}")->getAlignment()->setHorizontal('center');
            if ($i === 0 || $i === 2) $sh->getStyle("A{$r}")->getFont()->setBold(true)->setSize($i === 0 ? 14 : 12);
            $r++;
        }
        $r++;

        $first = $r;
        foreach ($rows as $row) {
            foreach ($row['c'] as $c => $val) {
                $cell = Coordinate::stringFromColumnIndex($c + 1) . $r;
                if (is_float($val) || is_int($val)) $sh->setCellValue($cell, $val);
                else $sh->setCellValueExplicit($cell, (string) $val, DataType::TYPE_STRING);
            }
            $rr = "A{$r}:{$last}{$r}";
            switch ($row['k']) {
                case 'head':
                    $sh->getStyle($rr)->applyFromArray([
                        'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D4ED8']],
                    ]);
                    $sh->getStyle("B{$r}:{$last}{$r}")->getAlignment()->setHorizontal('right');
                    break;
                case 'sec':
                    $sh->mergeCells($rr);
                    $sh->getStyle($rr)->applyFromArray([
                        'font' => ['bold' => true, 'italic' => true],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
                    ]);
                    break;
                case 'sum':
                case 'bold':
                    $sh->getStyle($rr)->getFont()->setBold(true);
                    $sh->getStyle($rr)->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN);
                    break;
                case 'grand':
                    $sh->getStyle($rr)->applyFromArray([
                        'font'    => ['bold' => true],
                        'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF2FF']],
                        'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN], 'bottom' => ['borderStyle' => Border::BORDER_DOUBLE]],
                    ]);
                    break;
                default:
                    $sh->getStyle("A{$r}")->getFont()->setItalic(true);
            }
            $r++;
        }
        $end = $r - 1;
        $sh->getStyle("B{$first}:{$last}{$end}")->getNumberFormat()->setFormatCode('#,##0.00;(#,##0.00)');
        $sh->getStyle("B{$first}:{$last}{$end}")->getAlignment()->setHorizontal('right');
        $sh->getStyle("A{$first}:{$last}{$end}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
        $sh->getColumnDimension('A')->setWidth(46);
        for ($c = 2; $c <= $nCols; $c++) $sh->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setWidth(15);
        $sh->freezePane('B' . ($first + 1));
        $sh->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        $sh->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($first, $first);
        return $ss;
    }

    /* ======================= E-Sub Report print (old E_Sub_Report → File Type Excel / PDF) ======================= */
    /* GET /api/print/esub */
    public function esubPrint(Request $request)
    {
        $d = $request->validate([
            'type'   => ['required', 'in:P,S,1601EQ_IT,1601EQ_VT,1601EQ_PE,1604E'],
            'format' => ['nullable', 'in:xlsx,pdf'],
            'cols'   => ['nullable', 'string', 'max:500'],        // ticked columns, e.g. "date,tin,name,total" (empty = all, as before)
        ]);
        $format = $d['format'] ?? 'xlsx';
        $pickCols = array_values(array_filter(array_map('trim', explode(',', (string) ($d['cols'] ?? '')))));
 
        // Sales / Purchase Summary as PDF → the BIR RELIEF printout (Summary List of Sales / Purchases), per taxable month
        if ($format === 'pdf' && in_array($d['type'], ['P', 'S'], true)) {
            $ss = $this->reliefSheet($request, $d['type'], $pickCols);      // same RELIEF printout, only the ticked columns
            $pdf = $this->toPdf($ss);
            $who = $this->addedByFor($request) ?? 'report';
            $base = $d['type'] === 'S' ? 'SummaryListOfSales' : 'SummaryListOfPurchases';
            return response()->download($pdf, "{$base}-{$who}.pdf", ['Content-Type' => 'application/pdf'], 'inline')
                ->deleteFileAfterSend(true);
        }
 
        // same lines and totals as the screen (ReportController::esubReport validates from/to/year)
        $v = $this->esubReport($request)->getData(true);
        $type = $d['type'];
        $isVat = in_array($type, ['P', 'S'], true);
        $is1604 = $type === '1604E';
 
        /* ---------- old blocks: a = captions, b = lines, m = master, n = footer ---------- */
        if ($isVat) {
            $caps = ['#', 'TIN', 'Registered Name', 'Street and Barangay', 'City/Municipality/Province/Country',
                'PHP Amount', 'Net of VAT', $type === 'S' ? 'Output VAT' : 'Input VAT', 'VAT Exempt', 'Zero Rated'];
            $keys = ['tin', 'name', 'address', 'city', 'php', 'net', 'vat', 'exempt', 'zero'];
            $sumKeys = ['php', 'net', 'vat', 'exempt', 'zero'];
        } else {
            $caps = ['#', 'TIN', 'Branch Code', 'Registered Name', 'ATC', 'Amount', 'Tax Rate', 'Tax Withheld'];
            $keys = ['tin', 'branch', 'name', 'atc', 'base', 'rate', 'tax'];
            $sumKeys = ['base', 'tax'];
        }
        $money = array_merge($sumKeys, ['rate']);
 
        $data = [];
        foreach ($v['rows'] as $i => $r) {
            $line = [$i + 1];
            foreach ($keys as $k) {
                $val = $r[$k] ?? '';
                $line[] = in_array($k, $money, true) ? (float) $val : (string) $val;
            }
            $data[] = $line;
        }
 
        $footer = array_map(fn ($k) => (float) ($v['totals'][$k] ?? 0), $sumKeys);
        $footer[] = now('Asia/Manila')->format('l, F j, Y');                  // old $formattedDate
 
        $company = $v['company'] ?? [];
        $tin = (string) ($company['tin'] ?? '');
        $master = [
            'ClientName' => (string) ($company['name'] ?? ''),
            'TIN'        => preg_replace('/^(\d{3})(\d{3})(\d{3})(\d{3,5})?$/', '$1-$2-$3-$4', $tin) ?: $tin,
            'MainBranch' => (int) substr($tin, 9) === 0 ? 'MAIN' : 'BRANCH',
            'Address'    => (string) ($company['address'] ?? ''),
            'LastDate'   => $is1604 ? (string) $request->input('year') : $this->esPeriodText($request->input('from'), $request->input('to') ?: $request->input('from')),
            'Title'      => (string) ($v['title'] ?? ''),
        ];
 
        $names = ['P' => 'PurchasesSummary', 'S' => 'SalesSummary', '1604E' => 'Report1604E'];
        $base = $names[$type] ?? 'Report1601EQ';
 
        // columns ticked on the screen → same E-Sub sheet layout, only those columns
        if ($pickCols) {
            $ss = $this->esubColsSheet($v, $pickCols, $master);
            $who = $this->addedByFor($request) ?? 'report';
            if ($format === 'pdf') {
                $pdf = $this->toPdf($ss);
                return response()->download($pdf, "{$base}-{$who}.pdf", ['Content-Type' => 'application/pdf'], 'inline')
                    ->deleteFileAfterSend(true);
            }
            $xlsx = $this->tempFile('xlsx');
            (new Xlsx($ss))->save($xlsx);
            $ss->disconnectWorksheets();
            return response()->download($xlsx, "{$base}-{$who}.xlsx", [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(true);
        }
        $templates = ['P' => 'PurchasesSummary.xlsx', 'S' => 'SalesSummary.xlsx', '1604E' => 'Report1604E.xlsx'];
        $template = $this->template($templates[$type] ?? 'Report1601EQ2.xlsx');
 
        $blocks = [
            'a' => array_combine(array_map(fn ($n) => 'cap' . $n, range(1, count($caps))), $caps),
            'm' => $master,
            'n' => array_combine(array_map(fn ($n) => 'data' . $n, range(1, count($footer))), $footer),
        ];
        $ss = is_file($template)
            ? $this->fillTemplate($template, $blocks, $data)
            : $this->esubSheet($caps, $data, $footer, $master, count($sumKeys), $isVat);
 
        $who = $this->addedByFor($request) ?? 'report';
 
        if ($format === 'pdf') {
            $pdf = $this->toPdf($ss);                                        // stops with a clear message if it can't
            return response()->download($pdf, "{$base}-{$who}.pdf", ['Content-Type' => 'application/pdf'], 'inline')
                ->deleteFileAfterSend(true);
        }
 
        $xlsx = $this->tempFile('xlsx');
        (new Xlsx($ss))->save($xlsx);
        $ss->disconnectWorksheets();
 
        return response()->download($xlsx, "{$base}-{$who}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }
    /** E-Sub with the ticked columns only (same lines / totals as the screen): header, captions, lines, Total */
    private function esubColsSheet(array $v, array $pick, array $master): Spreadsheet
    {
        $cols = array_values(array_filter($v['columns'] ?? [], fn ($c) => in_array($c['key'], $pick, true)));
        if (!$cols) $cols = $v['columns'] ?? [];
 
        $ss = new Spreadsheet();
        $sh = $ss->getActiveSheet();
        $sh->setTitle(substr(preg_replace('/[\\\\\/?*\[\]:]/', '-', $master['Title'] ?: 'E-Sub'), 0, 31));
        $n = count($cols) + 1;                                            // + the # column
        $last = Coordinate::stringFromColumnIndex($n);
        $text = fn (string $cell, $val) => $sh->setCellValueExplicit($cell, (string) $val, DataType::TYPE_STRING);
        $tinText = function ($t): string {                               // 123456789000 → 123-456-789-000
            $d = preg_replace('/\D/', '', (string) $t);
            return strlen($d) >= 9 ? implode('-', array_filter(str_split(substr($d, 0, 9), 3)) + (strlen($d) > 9 ? [3 => substr($d, 9)] : [])) : (string) $t;
        };
 
        // header
        $r = 1;
        foreach ([$master['ClientName'], $master['TIN'] . '  ·  ' . $master['MainBranch'], $master['Address'], $master['Title'], $master['LastDate']] as $i => $t) {
            $text("A{$r}", $t);
            $sh->mergeCells("A{$r}:{$last}{$r}");
            $sh->getStyle("A{$r}")->getAlignment()->setHorizontal('center');
            if ($i === 0 || $i === 3) $sh->getStyle("A{$r}")->getFont()->setBold(true)->setSize($i === 0 ? 14 : 12);
            $r++;
        }
        $r++;
 
        // captions
        $head = $r;
        $text("A{$r}", '#');
        foreach ($cols as $i => $c) $text(Coordinate::stringFromColumnIndex($i + 2) . $r, $c['label']);
        $sh->getStyle("A{$r}:{$last}{$r}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D4ED8']],
            'alignment' => ['wrapText' => true, 'vertical' => 'center'],
        ]);
        $r++;
 
        // lines
        $rows = $v['rows'] ?? [];
        if (!$rows) {
            $text("A{$r}", 'No transactions for this period.');
            $sh->mergeCells("A{$r}:{$last}{$r}");
            $r++;
        }
        foreach ($rows as $k => $row) {
            $sh->setCellValue("A{$r}", $k + 1);
            foreach ($cols as $i => $c) {
                $cell = Coordinate::stringFromColumnIndex($i + 2) . $r;
                $val = $row[$c['key']] ?? '';
                if (!empty($c['money']) || !empty($c['pct'])) $sh->setCellValue($cell, (float) $val);
                else $text($cell, $c['key'] === 'tin' ? $tinText($val) : $val);
            }
            $r++;
        }
 
        // Total (money columns)
        $text('B' . $r, 'Total');
        foreach ($cols as $i => $c) {
            if (!empty($c['money']) && isset($v['totals'][$c['key']])) {
                $sh->setCellValue(Coordinate::stringFromColumnIndex($i + 2) . $r, (float) $v['totals'][$c['key']]);
            }
        }
        $sh->getStyle("A{$r}:{$last}{$r}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF2FF']],
            'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN], 'bottom' => ['borderStyle' => Border::BORDER_DOUBLE]],
        ]);
 
        // number formats / alignment per column
        foreach ($cols as $i => $c) {
            $col = Coordinate::stringFromColumnIndex($i + 2);
            $rng = "{$col}" . ($head + 1) . ":{$col}{$r}";
            if (!empty($c['money'])) $sh->getStyle($rng)->getNumberFormat()->setFormatCode('#,##0.00;(#,##0.00)');
            if (!empty($c['pct'])) $sh->getStyle($rng)->getNumberFormat()->setFormatCode('0.00"%"');
            if (!empty($c['money']) || !empty($c['pct'])) $sh->getStyle("{$col}{$head}:{$col}{$r}")->getAlignment()->setHorizontal('right');
            $sh->getColumnDimension($col)->setAutoSize(true);
        }
        $sh->getStyle("A{$head}:{$last}{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
 
        $r += 2;
        $text("A{$r}", 'Printed on ' . now('Asia/Manila')->format('l, F j, Y'));
        $sh->getStyle("A{$r}")->getFont()->setItalic(true)->setSize(9);
 
        $sh->getColumnDimension('A')->setWidth(6);
        $sh->freezePane('A' . ($head + 1));
        $sh->getPageSetup()->setOrientation(count($cols) > 6 ? PageSetup::ORIENTATION_LANDSCAPE : PageSetup::ORIENTATION_PORTRAIT)
            ->setFitToPage(true)->setFitToWidth(1)->setFitToHeight(0);
        $sh->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($head, $head);
        return $ss;
    }
private function reliefSheet(Request $request, string $type, array $pick = []): Spreadsheet
    {
        // RELIEF printout columns (key → caption); $pick = the ticked ones (empty = the old 8 columns)
        $isSalesCap = $type === 'S';
        $ALL = [
            'date'   => 'Transaction Date',
            'tin'    => 'T.I.N.',
            'name'   => 'Registered Name',
            'total'  => $isSalesCap ? 'Total Sales' : 'Total Purchases',
            'zero'   => 'Zero Rated',
            'exempt' => 'Exempt',
            'gross'  => 'Gross Taxable',
            'net'    => 'Taxable Net',
            'tax'    => $isSalesCap ? 'Output Tax' : 'Input Tax',
        ];
        $keys = array_values(array_filter(array_keys($ALL), fn ($k) => in_array($k, $pick, true)));
        if (!$keys) $keys = ['tin', 'name', 'total', 'zero', 'exempt', 'gross', 'net', 'tax'];
        $NUM = ['total', 'zero', 'exempt', 'gross', 'net', 'tax'];
        $colOf = [];
        foreach ($keys as $i => $k) $colOf[$k] = Coordinate::stringFromColumnIndex($i + 1);
        $lastCol = Coordinate::stringFromColumnIndex(count($keys));
        $nCols = count($keys);
        $isSales = $type === 'S';
        $from = (string) $request->input('from');
        $to = (string) ($request->input('to') ?: $from);
        if ($to < $from) [$from, $to] = [$to, $from];
 
        // month by month (same numbers as the screen for that month)
        $months = [];
        $company = null;
        for ($m = \Carbon\Carbon::createFromFormat('Y-m-d', "{$from}-01"); $m->format('Y-m') <= $to; $m->addMonth()) {
            $ym = $m->format('Y-m');
            $one = $this->esubReport($request->duplicate(array_merge($request->query(), ['from' => $ym, 'to' => $ym, '_one_month' => 1])))->getData(true);
            $company ??= $one['company'] ?? [];
            // one line per TIN + name (RELIEF lists each TIN once a month)
            $lines = [];
            foreach ($one['rows'] ?? [] as $r) {
                $k = ($r['tin'] ?? '') . '|' . mb_strtoupper(trim((string) ($r['name'] ?? '')));
                $lines[$k] ??= ['tin' => (string) ($r['tin'] ?? ''), 'name' => (string) ($r['name'] ?? ''),
                    'addr' => trim(($r['address'] ?? '') . ' ' . ($r['city'] ?? '')), 'net' => 0.0, 'vat' => 0.0, 'exempt' => 0.0, 'zero' => 0.0,
                    'd1' => '', 'd2' => ''];
                foreach (['net', 'vat', 'exempt', 'zero'] as $f) $lines[$k][$f] += (float) ($r[$f] ?? 0);
                // Transaction Date: first – last date of this TIN in the month
                $a = (string) ($r['date_from'] ?? '');
                $b = (string) ($r['date_to'] ?? $a);
                if ($a !== '' && ($lines[$k]['d1'] === '' || $a < $lines[$k]['d1'])) $lines[$k]['d1'] = $a;
                if ($b !== '' && ($lines[$k]['d2'] === '' || $b > $lines[$k]['d2'])) $lines[$k]['d2'] = $b;
            }
            if ($lines) $months[$ym] = array_values($lines);
        }
        $company ??= [];
 
        $ss = new Spreadsheet();
        $ss->getProperties()->setCustomProperty('pdfKeepWidths', true);   // pdfLayout: don't make these columns narrower
        $ss->getProperties()->setCustomProperty('pdfFitWidth', true);     // pdfLayout: fill the page width, small margins
        $sh = $ss->getActiveSheet();
        $sh->setTitle($isSales ? 'Summary List of Sales' : 'Summary List of Purchases');
        $ss->getDefaultStyle()->getFont()->setName('Arial')->setSize(9);
 
        $mono = ['font' => ['name' => 'Courier New', 'size' => 8]];
        $line = fn (string $rng, string $where = 'bottom', string $style = Border::BORDER_THIN) =>
            $sh->getStyle($rng)->getBorders()->{'get' . ucfirst($where)}()->setBorderStyle($style);
        $text = fn (string $cell, $v) => $sh->setCellValueExplicit($cell, (string) $v, DataType::TYPE_STRING);
        $tinText = function (string $t): string {
            $d = preg_replace('/\D/', '', $t);
            if (strlen($d) < 9) return '-     -';
            return substr($d, 0, 3) . '-' . substr($d, 3, 3) . '-' . substr($d, 6, 3);
        };
 
        // ---------- header ----------
        $r = 1;
        foreach (['Bureau of Internal Revenue', 'Reconciliation of Listings for Enforcement System',
                     $isSales ? 'Summary List of Sales' : 'Summary List of Purchases'] as $t) {
            $text("A{$r}", $t);
            $r++;
        }
        $text("A{$r}", 'Report Date : ' . now('Asia/Manila')->format('d F Y'));
        $sh->getStyle("A1:A{$r}")->getFont()->setSize(10);
        $line("A{$r}:" . Coordinate::stringFromColumnIndex(max(8, $nCols)) . $r);
        $r += 2;
 
        $ownerTin = preg_replace('/\D/', '', (string) ($company['tin'] ?? ''));
        $addr = (string) ($company['address'] ?? '');
        [$addr1, $addr2] = array_pad(array_map('trim', explode(',', $addr, 2)), 2, '');
 
        // label in A, value in B:D (merged) – columns keep their widths in the PDF, so nothing runs over
        $owner = function (int $row, string $label, string $value, bool $strong = false) use ($sh, $text) {
            $text("A{$row}", $label);
            $text("B{$row}", $value);
            $sh->mergeCells("B{$row}:D{$row}");
            if ($strong) $sh->getStyle("B{$row}")->getFont()->setBold(true)->setItalic(true);
        };
        $hdrLast = Coordinate::stringFromColumnIndex(max(8, $nCols));     // the owner block keeps the old 8-column width
        $top = $r;
        $owner($r, 'T.I.N. of Owner :', $tinText($ownerTin), true);
        $r++;
        $owner($r, 'Registered Name :', mb_strtoupper((string) ($company['name'] ?? '')));
        $text("E{$r}", "Owner's Address:");
        $sh->getStyle("E{$r}")->getAlignment()->setHorizontal('right');
        $text("F{$r}", mb_strtoupper($addr1));
        $sh->mergeCells("F{$r}:{$hdrLast}{$r}");
        $sh->getStyle("F{$r}")->getAlignment()->setHorizontal('left');
        $r++;
        $owner($r, 'Trade Name :', mb_strtoupper((string) ($company['trade_name'] ?? '')));
        $text("F{$r}", mb_strtoupper($addr2));
        $sh->mergeCells("F{$r}:{$hdrLast}{$r}");
        $sh->getStyle("F{$r}")->getAlignment()->setHorizontal('left');
        $sh->getStyle("A{$top}:{$hdrLast}{$r}")->getFont()->setSize(10);
        $line("A{$r}:{$hdrLast}{$r}");
        $headEnd = $r;                                     // BIR + owner header: printed on top of every page
        $r += 2;
 
        // ---------- columns (only the ticked ones, in this order) ----------
        // numbers of a line: total, zero, exempt, gross, net, tax
        $nums = fn (array $l) => ['total' => $l['net'] + $l['zero'] + $l['exempt'], 'zero' => $l['zero'], 'exempt' => $l['exempt'],
            'gross' => $l['net'] + $l['vat'], 'net' => $l['net'], 'tax' => $l['vat']];
        $putNums = function (int $row, array $vals) use ($sh, $colOf) {
            foreach ($vals as $k => $v) if (isset($colOf[$k])) $sh->setCellValue($colOf[$k] . $row, round($v, 2));
        };
        $numKeys = array_values(array_filter($keys, fn ($k) => in_array($k, $NUM, true)));
        $numRange = fn (int $row) => $numKeys ? $colOf[$numKeys[0]] . $row . ':' . $colOf[end($numKeys)] . $row : null;
        // "Total for the Taxable Month" / "Report Totals" go in the last text column before the numbers (else column A)
        $textKeys = array_values(array_filter($keys, fn ($k) => !in_array($k, $NUM, true)));
        $labelCol = $textKeys ? $colOf[end($textKeys)] : 'A';
        $dateText = function (string $a, string $b): string {
            if ($a === '') return '';
            $b = $b ?: $a;
            return $a === $b ? date('M d Y', strtotime($a)) : date('M d', strtotime($a)) . ' – ' . date('M d Y', strtotime($b));
        };
        $numCells = [];                                    // only these get the number format / right alignment
        $grand = array_fill_keys($NUM, 0.0);
        $MON = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
 
        if (!$months) {
            $text("A{$r}", 'No transactions for this period.');
            $r++;
        }
 
        $lastYm = array_key_last($months);
        foreach ($months as $ym => $lines) {
            // Taxable Month
            $text("A{$r}", 'Taxable Month');
            $text("B{$r}", $MON[(int) substr($ym, 5, 2) - 1] . ', ' . substr($ym, 0, 4));
            $sh->getStyle("A{$r}")->getFont()->setBold(true);
            $sh->getStyle("B{$r}")->getFont()->setItalic(true);
            $sh->getStyle("A{$r}:B{$r}")->getFont()->setSize(10);
            $r++;
 
            // column captions (lines above and below)
            foreach ($keys as $k) $text($colOf[$k] . $r, $ALL[$k]);
            $sh->getStyle("A{$r}:{$lastCol}{$r}")->getFont()->setBold(true);
            foreach (['tin', 'date'] as $k) if (isset($colOf[$k])) $sh->getStyle($colOf[$k] . $r)->getAlignment()->setHorizontal('center');
            foreach ($numKeys as $k) $sh->getStyle($colOf[$k] . $r)->getAlignment()->setHorizontal('right')->setIndent(1);
            $line("A{$r}:{$lastCol}{$r}", 'top');
            $line("A{$r}:{$lastCol}{$r}");
            $r++;
 
            $sum = array_fill_keys($NUM, 0.0);
            foreach ($lines as $l) {
                $vals = $nums($l);
                if (isset($colOf['date'])) $text($colOf['date'] . $r, $dateText($l['d1'], $l['d2']));
                if (isset($colOf['tin'])) $text($colOf['tin'] . $r, $tinText($l['tin']));
                if (isset($colOf['name'])) {
                    $text($colOf['name'] . $r, mb_strtoupper($l['name']));
                    $sh->getStyle($colOf['name'] . $r)->getAlignment()->setWrapText(true)->setVertical('top');
                }
                $sh->getStyle("A{$r}:{$lastCol}{$r}")->getAlignment()->setVertical('top');
                $putNums($r, $vals);
                if ($rng = $numRange($r)) $numCells[] = $rng;
                $sh->getStyle("A{$r}:{$lastCol}{$r}")->applyFromArray($mono);
                foreach (['tin', 'date'] as $k) if (isset($colOf[$k])) $sh->getStyle($colOf[$k] . $r)->getAlignment()->setHorizontal('center');
                $r++;
                if ($l['addr'] !== '' && isset($colOf['name'])) {
                    $text($colOf['name'] . $r, mb_strtoupper($l['addr']));
                    $sh->getStyle($colOf['name'] . $r)->applyFromArray($mono);
                    $r++;
                }
                foreach ($vals as $k => $v) $sum[$k] += $v;
            }
 
            // Total for the Taxable Month
            $text("{$labelCol}{$r}", 'Total for the Taxable Month');
            $putNums($r, $sum);
            if ($rng = $numRange($r)) { $numCells[] = $rng; $sh->getStyle($rng)->applyFromArray($mono); }
            $sh->getStyle("{$labelCol}{$r}")->getFont()->setBold(true)->setSize(10);
            $sh->getStyle("{$labelCol}{$r}")->getAlignment()->setHorizontal('right');
            $line("A{$r}:{$lastCol}{$r}", 'top');
            // one page per month: new page after this month's total (the last month keeps the Report Totals)
            if ($ym !== $lastYm) $sh->setBreak("A{$r}", \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet::BREAK_ROW);
            $r += 2;
            foreach ($sum as $k => $v) $grand[$k] += $v;
        }
 
        // Report Totals (double lines)
        $text("{$labelCol}{$r}", 'Report Totals');
        $putNums($r, $grand);
        if ($rng = $numRange($r)) { $numCells[] = $rng; $sh->getStyle($rng)->applyFromArray($mono); }
        $sh->getStyle("{$labelCol}{$r}")->getFont()->setBold(true)->setSize(11);
        $sh->getStyle("{$labelCol}{$r}")->getAlignment()->setHorizontal('right');
        $line("A{$r}:{$lastCol}{$r}", 'top', Border::BORDER_DOUBLE);
        $line("A{$r}:{$lastCol}{$r}", 'bottom', Border::BORDER_DOUBLE);
 
        // numbers: 1,234.56 / -1,234.56, right aligned
        foreach ($numCells as $rng) {
            $sh->getStyle($rng)->getNumberFormat()->setFormatCode('#,##0.00;-#,##0.00');
            $sh->getStyle($rng)->getAlignment()->setHorizontal('right')->setIndent(1);   // a space between the columns
        }
 
        // column widths + page
        // Courier numbers need room: "1,793,200.00" = 12 characters + the indent
        $W = ['date' => 22, 'tin' => 17, 'name' => 46, 'total' => 18, 'zero' => 17, 'exempt' => 17, 'gross' => 18, 'net' => 18, 'tax' => 17];
        foreach ($keys as $k) $sh->getColumnDimension($colOf[$k])->setWidth($W[$k]);
        // the owner block (A–H) keeps its old widths where the table has fewer columns
        foreach (['A' => 17, 'B' => 46, 'C' => 18, 'D' => 17, 'E' => 17, 'F' => 18, 'G' => 18, 'H' => 17] as $col => $w) {
            if (Coordinate::columnIndexFromString($col) > $nCols) $sh->getColumnDimension($col)->setWidth($w);
        }
        $sh->setShowGridlines(false);
        $sh->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToPage(true)->setFitToWidth(1)->setFitToHeight(0);
        $sh->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(1, $headEnd);
        $sh->getPageMargins()->setLeft(0.1)->setRight(0.1)->setTop(0.15)->setBottom(0.15)->setHeader(0)->setFooter(0);
        return $ss;
    }
    /** "July 2026" or "July to September 2026" (old $LastDate) */
    private function esPeriodText(?string $from, ?string $to): string
    {
        if (!$from) return '';
        $f = \DateTime::createFromFormat('!Y-m', $from);
        $t = \DateTime::createFromFormat('!Y-m', $to ?: $from) ?: $f;
        if (!$f) return $from;
        if ($t < $f) [$f, $t] = [$t, $f];
        if ($f == $t) return $f->format('F Y');
        return $f->format('Y') === $t->format('Y')
            ? $f->format('F') . ' to ' . $t->format('F Y')
            : $f->format('F Y') . ' to ' . $t->format('F Y');
    }

    /**
     * Old OpenTBS merge for templates with one-row blocks (a, m, n → [a.cap1], [m.ClientName], [n.data1] …)
     * and one repeating block (b → the row with [b.data1] … repeats per line).
     */
    private function fillTemplate(string $template, array $singles, array $rows, string $repeat = 'b', ?array &$at = null): Spreadsheet
    {
        $ss = IOFactory::load($template);
        $sh = $ss->getSheet(0);                                         // OPENTBS_SELECT_SHEET, 1

        $put = function ($coord, $val) use ($sh) {
            if (is_float($val) || is_int($val)) $sh->setCellValue($coord, $val);
            else $sh->setCellValueExplicit($coord, (string) $val, DataType::TYPE_STRING);
        };

        // 1) single-row blocks, anywhere on the sheet (before rows are inserted)
        $blockRow = null;
        $colOf = [];
        foreach ($sh->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $text = $cell->getValue();
                if (!is_string($text) || !str_contains($text, '[')) continue;

                if (preg_match('/\[' . $repeat . '\.data(\d+)[^\]]*\]/i', $text, $m)) {
                    $blockRow ??= $row->getRowIndex();
                    if ($row->getRowIndex() === $blockRow) $colOf[(int) $m[1]] = $cell->getColumn();
                    continue;
                }

                // a whole-cell field keeps its number type; fields inside text are replaced as text
                if (preg_match('/^\s*\[(\w)\.(\w+)[^\]]*\]\s*$/', $text, $m) && isset($singles[$m[1]])) {
                    $put($cell->getCoordinate(), $singles[$m[1]][$m[2]] ?? '');
                    continue;
                }
                $new = preg_replace_callback('/\[(\w)\.(\w+)[^\]]*\]/', function ($m) use ($singles) {
                    if (!isset($singles[$m[1]])) return $m[0];
                    $val = $singles[$m[1]][$m[2]] ?? '';
                    return is_float($val) ? number_format($val, 2) : (string) $val;
                }, $text);
                if ($new !== $text) $put($cell->getCoordinate(), $new);
            }
        }
        if (!$blockRow) return $ss;
        $at = ['row' => $blockRow, 'cols' => $colOf];                  // data n → column letter (1-based n)

        // 2) the repeating block (rows below, like the footer, move down)
        if (count($rows) > 1) $sh->insertNewRowBefore($blockRow + 1, count($rows) - 1);
        if (!$rows) {
            foreach ($colOf as $col) $sh->setCellValue("{$col}{$blockRow}", null);
            return $ss;
        }
        foreach ($rows as $i => $data) {
            foreach ($colOf as $n => $col) $put($col . ($blockRow + $i), $data[$n - 1] ?? '');
        }
        return $ss;
    }

    /** no template: same layout as the old E-Sub sheets */
    private function esubSheet(array $caps, array $rows, array $footer, array $master, int $nSum, bool $isVat): Spreadsheet
    {
        $ss = new Spreadsheet();
        $sh = $ss->getActiveSheet();
        $sh->setTitle(substr(preg_replace('/[\\\\\/?*\[\]:]/', '-', $master['Title'] ?: 'E-Sub'), 0, 31));
        $nCols = count($caps);
        $last = Coordinate::stringFromColumnIndex($nCols);
        $firstMoney = $nCols - ($isVat ? $nSum : 3) + 1;               // VAT: last 5 · 1601EQ/1604E: Amount, Rate, Tax

        $r = 1;
        foreach ([$master['ClientName'], $master['TIN'] . '  ·  ' . $master['MainBranch'], $master['Address'], $master['Title'], $master['LastDate']] as $i => $t) {
            $sh->setCellValueExplicit("A{$r}", (string) $t, DataType::TYPE_STRING);
            $sh->mergeCells("A{$r}:{$last}{$r}");
            $sh->getStyle("A{$r}")->getAlignment()->setHorizontal('center');
            if ($i === 0 || $i === 3) $sh->getStyle("A{$r}")->getFont()->setBold(true)->setSize($i === 0 ? 14 : 12);
            $r++;
        }
        $r++;

        $head = $r;
        foreach ($caps as $c => $t) $sh->setCellValueExplicit(Coordinate::stringFromColumnIndex($c + 1) . $r, $t, DataType::TYPE_STRING);
        $sh->getStyle("A{$r}:{$last}{$r}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D4ED8']],
            'alignment' => ['wrapText' => true, 'vertical' => 'center'],
        ]);
        $r++;

        if (!$rows) {
            $sh->setCellValue("A{$r}", 'No transactions for this period.');
            $sh->mergeCells("A{$r}:{$last}{$r}");
            $r++;
        }
        foreach ($rows as $data) {
            foreach ($data as $c => $val) {
                $cell = Coordinate::stringFromColumnIndex($c + 1) . $r;
                if (is_float($val) || is_int($val)) $sh->setCellValue($cell, $val);
                else $sh->setCellValueExplicit($cell, (string) $val, DataType::TYPE_STRING);
            }
            $r++;
        }

        // Total row: VAT → last 5 columns · 1601EQ/1604E → Amount and Tax Withheld
        $sh->setCellValue("B{$r}", 'Total');
        $sumCols = $isVat ? range($nCols - $nSum + 1, $nCols) : [$nCols - 2, $nCols];
        foreach ($sumCols as $i => $c) $sh->setCellValue(Coordinate::stringFromColumnIndex($c) . $r, $footer[$i]);
        $sh->getStyle("A{$r}:{$last}{$r}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF2FF']],
            'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN], 'bottom' => ['borderStyle' => Border::BORDER_DOUBLE]],
        ]);

        $fm = Coordinate::stringFromColumnIndex($firstMoney);
        $sh->getStyle("{$fm}" . ($head + 1) . ":{$last}{$r}")->getNumberFormat()->setFormatCode('#,##0.00;(#,##0.00)');
        if (!$isVat) $sh->getStyle(Coordinate::stringFromColumnIndex($nCols - 1) . ($head + 1) . ':' . Coordinate::stringFromColumnIndex($nCols - 1) . $r)->getNumberFormat()->setFormatCode('0.00"%"');
        $sh->getStyle("{$fm}{$head}:{$last}{$r}")->getAlignment()->setHorizontal('right');
        $sh->getStyle("A{$head}:{$last}{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');

        $r += 2;
        $sh->setCellValueExplicit("A{$r}", 'Printed on ' . end($footer), DataType::TYPE_STRING);
        $sh->getStyle("A{$r}")->getFont()->setItalic(true)->setSize(9);

        $sh->getColumnDimension('A')->setWidth(6);
        for ($c = 2; $c <= $nCols; $c++) $sh->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setAutoSize(true);
        $sh->freezePane('A' . ($head + 1));
        $sh->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        $sh->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($head, $head);
        return $ss;
    }

    /** empty temp file name with an extension */
    private function tempFile(string $ext): string
    {
        $dir = storage_path('app/print-tmp');
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        return $dir . DIRECTORY_SEPARATOR . 'p' . bin2hex(random_bytes(6)) . '.' . $ext;
    }

    /**
     * Spreadsheet → PDF.
     * 1) LibreOffice (old: soffice --headless --convert-to pdf)
     * 2) if LibreOffice isn't there / fails: PhpSpreadsheet's PDF writer (mpdf, dompdf or tcpdf, if installed)
     * Stops with a readable 422 message when neither works.
     */
    /**
     * PDF layout for every report (called at the start of toPdf):
     *   · keeps portrait / landscape as the report has it
    *   · margins almost none (0.15" sides, 0.2" top/bottom, no header/footer space)
     *   · fonts under 10pt → 10pt (easier to read)
     *   · columns wider than their longest value are made narrower (only narrower, never wider)
     *   · then the page is zoomed so the columns fill the whole paper width
     *     (Excel "fit to width" only makes things smaller – this also makes small reports bigger)
    */
    private function pdfLayout(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sh): void
    {
        $ps = $sh->getPageSetup();
        // keep the report's own orientation (landscape when it has none)
        $portrait = $ps->getOrientation() === PageSetup::ORIENTATION_PORTRAIT;
        if (!$portrait) $ps->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        // a report can ask to fill the page width exactly with smaller margins (the RELIEF printout)
        $fitWidth = (bool) $sh->getParent()?->getProperties()->getCustomPropertyValue('pdfFitWidth');
        $sh->getPageMargins()->setLeft($fitWidth ? 0.1 : 0.15)->setRight($fitWidth ? 0.1 : 0.15)
            ->setTop($fitWidth ? 0.15 : 0.2)->setBottom($fitWidth ? 0.15 : 0.2)->setHeader(0)->setFooter(0);
        $ps->setHorizontalCentered(true);
 
        $lastCol = Coordinate::columnIndexFromString($sh->getHighestDataColumn());
        $lastRow = min($sh->getHighestDataRow(), 4000);                         // big reports: look at the first 4000 rows
        if ($lastCol < 1 || $lastRow < 1) return;
 
        // cells inside merged ranges (titles) don't decide a column's width
        $merged = [];
        foreach ($sh->getMergeCells() as $range) {
            foreach (Coordinate::extractAllCellReferencesInRange($range) as $ref) $merged[$ref] = true;
        }
 
        $need = array_fill(1, $lastCol, 0.0);                                    // longest value per column, in "characters at 11pt"
        for ($r = 1; $r <= $lastRow; $r++) {
            for ($c = 1; $c <= $lastCol; $c++) {
                $col = Coordinate::stringFromColumnIndex($c);
                $ref = $col . $r;
                if (!$sh->cellExists($ref)) continue;
                $cell = $sh->getCell($ref);
                $font = $sh->getStyle($ref)->getFont();
                $size = (float) ($font->getSize() ?: 11);
                if ($size < 10) { $font->setSize(10); $size = 10; }              // bigger text
                if (isset($merged[$ref])) continue;
                try { $text = (string) $cell->getFormattedValue(); } catch (\Throwable) { $text = (string) $cell->getValue(); }
                if ($text === '') continue;
                $len = max(array_map('mb_strlen', explode("\n", $text)));
                $need[$c] = max($need[$c], $len * ($size / 11) * ($font->getBold() ? 1.08 : 1));
            }
        }
 
        // narrower columns where there is empty space, then the total width
        // a report can keep its own column widths (e.g. the RELIEF printout with Courier numbers)
        $keep = (bool) $sh->getParent()?->getProperties()->getCustomPropertyValue('pdfKeepWidths');
        $default = $sh->getDefaultColumnDimension()->getWidth();
        $default = $default > 0 ? $default : 8.43;
        $total = 0.0;
        for ($c = 1; $c <= $lastCol; $c++) {
            $dim = $sh->getColumnDimension(Coordinate::stringFromColumnIndex($c));
            if (!$dim->getVisible()) continue;
            $w = $dim->getWidth();
            $w = $w > 0 ? $w : $default;
            if ($need[$c] > 0 && !$keep) {
                $fit = max(6, $need[$c] * 1.1 + 2);
                if ($fit < $w) { $w = $fit; $dim->setWidth($w); }
            }
            $total += $w;
        }
        if ($total <= 0) return;
 
        // fill the width: 1 page wide, as many pages tall as needed (page breaks are kept)
        if ($fitWidth) {
            $ps->setScale(100, false);
            $ps->setFitToPage(true)->setFitToWidth(1)->setFitToHeight(0);
            return;
        }
 
        // zoom so the columns fill the paper width (1 width unit ≈ 5.25pt, + a little cell padding)
        // paper [long side, short side] in inches – letter when not set
        [$long, $short] = [
            PageSetup::PAPERSIZE_A4 => [11.69, 8.27], PageSetup::PAPERSIZE_LEGAL => [14.0, 8.5], PageSetup::PAPERSIZE_FOLIO => [13.0, 8.5], PageSetup::PAPERSIZE_A3 => [16.54, 11.69],
        ][$ps->getPaperSize()] ?? [11.0, 8.5];
        $paper = $portrait ? $short : $long;
        $printable = ($paper - 0.3) * 72;
        $widthPts = $total * 5.25 + $lastCol * 3;
        $scale = (int) floor($printable / $widthPts * 100 * 0.97);
        $ps->setFitToWidth(0)->setFitToHeight(0)->setFitToPage(false);
        $ps->setScale(max(10, min(160, $scale)), false);
    }

    private function toPdf(Spreadsheet $ss): string
    {
        @set_time_limit(300);
        // bigger text, (almost) no margins, columns fill the page width
        foreach ($ss->getAllSheets() as $sh) $this->pdfLayout($sh);

        $xlsx = $this->tempFile('xlsx');
        (new Xlsx($ss))->save($xlsx);
        $outDir = dirname($xlsx);
        $pdf = $outDir . DIRECTORY_SEPARATOR . pathinfo($xlsx, PATHINFO_FILENAME) . '.pdf';
        $tried = [];

        // ---------- 1) LibreOffice ----------
        $win = PHP_OS_FAMILY === 'Windows';
        $candidates = array_filter([
            config('services.libreoffice.path'),
            env('LIBREOFFICE_PATH'),
            ...($win ? [
                'C:\\Program Files\\LibreOffice\\program\\soffice.com',        // .com waits until the file is done
                'C:\\Program Files\\LibreOffice\\program\\soffice.exe',
                'C:\\Program Files (x86)\\LibreOffice\\program\\soffice.com',
                'C:\\Program Files (x86)\\LibreOffice\\program\\soffice.exe',
            ] : ['/usr/bin/soffice', '/usr/bin/libreoffice', '/usr/local/bin/soffice', '/opt/libreoffice/program/soffice',
                 '/Applications/LibreOffice.app/Contents/MacOS/soffice']),
        ]);

        // one fixed profile (fast after the first run); a lock so two prints don't use it together
        $profile = storage_path('app/libreoffice-profile');
        $profileUrl = 'file:///' . ltrim(str_replace('\\', '/', $profile), '/');
        $lock = fopen(storage_path('app/libreoffice.lock'), 'c');

        foreach (array_unique($candidates) as $soffice) {
            if (!is_file($soffice)) { $tried[] = "{$soffice}: not found"; continue; }
            if ($win && str_ends_with(strtolower($soffice), '.exe') && is_file(substr($soffice, 0, -4) . '.com')) {
                $soffice = substr($soffice, 0, -4) . '.com';
            }

            $cmd = [$soffice, "-env:UserInstallation={$profileUrl}", '--headless', '--norestore', '--nologo',
                '--convert-to', 'pdf', '--outdir', $outDir, $xlsx];
            if ($lock) flock($lock, LOCK_EX);
            [$code, $out] = $this->run($cmd, 180);
            for ($i = 0; $i < 40 && !is_file($pdf); $i++) usleep(250000);   // the launcher can return a bit early
            if ($lock) flock($lock, LOCK_UN);

            if (is_file($pdf) && filesize($pdf) > 0) {
                if ($lock) fclose($lock);
                @unlink($xlsx);
                $ss->disconnectWorksheets();
                return $pdf;
            }
            $tried[] = "{$soffice}: exit {$code} " . trim(mb_substr($out, 0, 300));
        }
        if ($lock) fclose($lock);
        @unlink($xlsx);

        // ---------- 2) PhpSpreadsheet PDF writer ----------
        $writers = [
            'Mpdf\Mpdf'     => \PhpOffice\PhpSpreadsheet\Writer\Pdf\Mpdf::class,
            'Dompdf\Dompdf' => \PhpOffice\PhpSpreadsheet\Writer\Pdf\Dompdf::class,
            'TCPDF'         => \PhpOffice\PhpSpreadsheet\Writer\Pdf\Tcpdf::class,
        ];
        foreach ($writers as $lib => $writer) {
            if (!class_exists($lib)) continue;
            try {
                (new $writer($ss))->writeAllSheets()->save($pdf);
                if (is_file($pdf) && filesize($pdf) > 0) { $ss->disconnectWorksheets(); return $pdf; }
            } catch (\Throwable $e) {
                $tried[] = class_basename($writer) . ': ' . $e->getMessage();
            }
        }
        $ss->disconnectWorksheets();

        logger()->warning('E-Sub PDF failed', ['tried' => $tried]);
        abort(response()->json([
            'message' => "Couldn't make the PDF. Install LibreOffice (or run: composer require mpdf/mpdf), "
                . 'or set LIBREOFFICE_PATH in .env to your soffice.exe.',
            'tried'   => $tried,
        ], 422));
    }

    /** run a command without a shell (no quoting problems on Windows); returns [exit code, output] */
    private function run(array $cmd, int $timeout): array
    {
        $p = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($p)) return [-1, 'could not start'];
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $end = time() + $timeout;
        while (true) {
            $out .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $st = proc_get_status($p);
            if (!$st['running']) break;
            if (time() > $end) { proc_terminate($p); $out .= ' (timed out)'; break; }
            usleep(100000);
        }
        $out .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($p);
        return [isset($st['exitcode']) && $st['exitcode'] >= 0 ? $st['exitcode'] : $code, $out];
    }
    /* ======================= Journals print (old Sales / Purchase Receipts / Cash Disbursement / General Journal → Print) ======================= */
    /* GET /api/print/journal?tab=sales&filter_type=DM&from=2026-07&to=2026-09&branch=current&format=xlsx|pdf */
    public function journalPrint(Request $request)
    {
        $d = $request->validate([
            'tab'         => ['required', 'in:sales,purchases,disbursement,general'],
            'filter_type' => ['required', 'in:DM,DR,DE'],
            'from'        => ['required', 'string', 'max:10'],
            'to'          => ['nullable', 'string', 'max:10'],
            'branch'      => ['nullable', 'string', 'max:20'],
            'format'      => ['nullable', 'in:xlsx,pdf'],
        ]);
        $format = $d['format'] ?? 'xlsx';

        // tab → [screen method, title, old template, old file name]
        $map = [
            'sales'        => ['salesJournal',     'Sales Journal',             'CashReceiptsJournal.xlsx',     'Cash_Receipt_Journal'],
            'purchases'    => ['purchasesJournal', 'Purchase Receipts Journal', 'PurchaseReceiptsJournal.xlsx', 'Purchase_Receipts_Journal'],
            'disbursement' => ['expensesJournal',  'Cash Disbursement Journal', 'CashDisbursementJournal.xlsx', 'Cash_Disbursement_Journal'],
            'general'      => ['generalJournal',   'General Journal',           'GeneralJournal.xlsx',          'General_Journal'],
        ];
        [$method, $title, $templateName, $fileBase] = $map[$d['tab']];

        // same rows as the screen
        $v = $this->{$method}($request)->getData(true);
        $rows = $v['rows'] ?? [];

        // old ReportData: one line per row, a blank line between invoices, totals at the end
        $data = [];
        foreach ($rows as $i => $r) {
            $data[] = [
                (string) ($r['date'] ?? ''), (string) ($r['account_id'] ?? ''), (string) ($r['tran'] ?? ''),
                (string) ($r['name'] ?? ''), (string) ($r['description'] ?? ''),
                (float) ($r['debit'] ?? 0) ?: '', (float) ($r['credit'] ?? 0) ?: '',
            ];
            $next = $rows[$i + 1] ?? null;
            if (!$next || ($next['invoice_no'] ?? null) !== ($r['invoice_no'] ?? null)) $data[] = ['', '', '', '', '', '', ''];
        }
        $totDebit = round((float) ($v['totals']['debit'] ?? array_sum(array_column($rows, 'debit'))), 2);
        $totCredit = round((float) ($v['totals']['credit'] ?? array_sum(array_column($rows, 'credit'))), 2);
        $data[] = ['', '', '', '', '', $totDebit, $totCredit];

        $to = $d['to'] ?: $d['from'];
        $period = $d['filter_type'] === 'DE' ? $d['from'] : "{$d['from']} - {$to}";
        $company = $v['company'] ?? [];
        [, $account] = $this->journalScope($request, $d['branch'] ?? 'current');

        $caps = ['Date', 'Account ID', 'Tran', 'Name', 'Line Description', 'Debit Amnt', 'Credit Amnt'];
        $master = [
            'TradeName'        => (string) ($company['trade_name'] ?? ''),
            'TIN'              => (string) ($company['tin'] ?? ''),
            'MainBranch'       => strtoupper((string) ($account->branch_type ?? '')),
            'Address'          => (string) ($company['address'] ?? ''),
            'AccountingPeriod' => $period,
            'Title'            => $title,
        ];

        $template = $this->template($templateName);
        $ss = is_file($template)
            ? $this->fillTemplate($template, [
                'a' => array_combine(array_map(fn ($n) => 'cap' . $n, range(1, 7)), $caps),
                'm' => $master,
            ], $data)
            : $this->journalSheet($caps, $data, $master);

        $who = $request->user()?->username ?? $this->addedByFor($request) ?? 'report';

        if ($format === 'pdf') {
            $pdf = $this->toPdf($ss);
            return response()->download($pdf, "{$fileBase}-{$who}.pdf", ['Content-Type' => 'application/pdf'], 'inline')
                ->deleteFileAfterSend(true);
        }

        $xlsx = $this->tempFile('xlsx');
        (new Xlsx($ss))->save($xlsx);
        $ss->disconnectWorksheets();

        return response()->download($xlsx, "{$fileBase}-{$who}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /** no template: the journal as on screen */
    private function journalSheet(array $caps, array $data, array $master): Spreadsheet
    {
        $ss = new Spreadsheet();
        $sh = $ss->getActiveSheet();
        $sh->setTitle(substr($master['Title'], 0, 31));

        $r = 1;
        $tin = $master['TIN'] . ($master['MainBranch'] ? '  ·  ' . $master['MainBranch'] : '');
        foreach ([$master['TradeName'], $tin, $master['Address'], $master['Title'], 'For the Period From : ' . $master['AccountingPeriod']] as $i => $t) {
            $sh->setCellValueExplicit("A{$r}", (string) $t, DataType::TYPE_STRING);
            $sh->mergeCells("A{$r}:G{$r}");
            $sh->getStyle("A{$r}")->getAlignment()->setHorizontal('center');
            if ($i === 0 || $i === 3) $sh->getStyle("A{$r}")->getFont()->setBold(true)->setSize($i === 0 ? 14 : 12);
            $r++;
        }
        $r++;

        $head = $r;
        foreach ($caps as $c => $t) $sh->setCellValueExplicit(Coordinate::stringFromColumnIndex($c + 1) . $r, $t, DataType::TYPE_STRING);
        $sh->getStyle("A{$r}:G{$r}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D4ED8']],
        ]);
        $sh->getStyle("F{$r}:G{$r}")->getAlignment()->setHorizontal('right');
        $r++;

        if (count($data) === 1) {                                     // only the totals line
            $sh->setCellValue("A{$r}", 'No entries for this period.');
            $sh->mergeCells("A{$r}:G{$r}");
            $r++;
        }
        foreach ($data as $line) {
            foreach ($line as $c => $val) {
                $cell = Coordinate::stringFromColumnIndex($c + 1) . $r;
                if (is_float($val) || is_int($val)) $sh->setCellValue($cell, $val);
                elseif ($val !== '') $sh->setCellValueExplicit($cell, (string) $val, DataType::TYPE_STRING);
            }
            $r++;
        }
        $end = $r - 1;

        // totals line: double underline like the old page
        $sh->getStyle("F{$end}:G{$end}")->applyFromArray([
            'font'    => ['bold' => true],
            'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN], 'bottom' => ['borderStyle' => Border::BORDER_DOUBLE]],
        ]);
        $sh->getStyle("F" . ($head + 1) . ":G{$end}")->getNumberFormat()->setFormatCode('#,##0.0000');
        $sh->getStyle("F{$end}:G{$end}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sh->getStyle("F{$head}:G{$end}")->getAlignment()->setHorizontal('right');

        foreach (['A' => 12, 'B' => 14, 'C' => 16, 'D' => 34, 'E' => 40, 'F' => 16, 'G' => 16] as $col => $w) {
            $sh->getColumnDimension($col)->setWidth($w);
        }
        $sh->freezePane('A' . ($head + 1));
        $sh->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        $sh->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($head, $head);
        return $ss;
    }
    /* ======================= Books & Ledger → Reports print (old Sales / Purchase / Expense Report → EXCEL ▾) ======================= */
    // kind → [title, Customer/Vendor caption, VAT caption, old ReportType (file name)]
    private const BOOK_REPORTS = [
        'sales'    => ['Sales Report',    'Customer', 'Output VAT', 'ReportSalesJournal'],
        'purchase' => ['Purchase Report', 'Vendor',   'Input VAT',  'ReportPurchaseJournal'],
        'expense'  => ['Expense Report',  'Vendor',   'Input VAT',  'ReportExpenseJournal'],
    ];

    /* POST /api/print/book-report — the rows on screen (after the column filters) → { token } */
    public function bookReportPrepare(Request $request)
    {
        $d = $request->validate([
            'kind'        => ['required', 'in:sales,purchase,expense'],
            'filter_type' => ['nullable', 'in:DM,DR,DE'],
            'from'        => ['required', 'string', 'max:10'],
            'to'          => ['nullable', 'string', 'max:10'],
            'branch'      => ['nullable', 'string', 'max:20'],
            'rows'        => ['present', 'array', 'max:20000'],
            'rows.*'      => ['array', 'max:15'],                  // data1 … data15 (old merge.php columns)
        ]);

        $rows = array_map(fn ($r) => array_map(
            fn ($v) => is_int($v) || is_float($v) ? (float) $v : mb_substr((string) ($v ?? ''), 0, 250),
            array_values($r)
        ), $d['rows']);

        $token = Str::random(32);
        Cache::put($this->bookReportKey($request, $token), [
            'kind'   => $d['kind'],
            'from'   => $d['from'],
            'to'     => $d['to'] ?: $d['from'],
            'branch' => $d['branch'] ?? 'current',
            'rows'   => $rows,
        ], now()->addMinutes(10));

        return response()->json(['token' => $token]);
    }

    /* GET /api/print/book-report/{token}?format=xlsx|pdf — old merge.php with SalesPurchase_Journal.xlsx */
    public function bookReportPrint(Request $request, string $token)
    {
        $format = $request->query('format') === 'pdf' ? 'pdf' : 'xlsx';
        $saved = Cache::pull($this->bookReportKey($request, $token));
        abort_if(!$saved, 404, 'This print has expired. Press Print again.');

        [$title, $party, $vatCap, $reportType] = self::BOOK_REPORTS[$saved['kind']];
        $caps = ['#', 'Date', 'TIN', $party, 'Document', 'Account Title', 'Amount', 'Currency', 'Ex Rate',
            'PHP', 'Net of VAT', $vatCap, 'VAT Exempt', 'Zero Rated', 'Non VAT'];

        // numbered lines + Total line (old PDF)
        $data = [];
        $sum = array_fill(0, 15, 0.0);
        $sumCols = [6, 9, 10, 11, 12, 13, 14];                  // Amount, PHP, Net, VAT, Exempt, Zero, Non VAT
        foreach ($saved['rows'] as $i => $r) {
            $line = array_pad(array_slice($r, 0, 15), 15, '');
            $line[0] = $i + 1;
            foreach ($sumCols as $c) $sum[$c] += (float) ($line[$c] ?: 0);
            $data[] = $line;
        }
        $total = array_fill(0, 15, '');
        $total[5] = 'Total';
        foreach ($sumCols as $c) $total[$c] = round($sum[$c], 2);
        $data[] = $total;

        [, $account] = $this->journalScope($request, $saved['branch']);
        $h = $this->companyHeader($account) ?? [];
        $master = [
            'ClientName' => (string) ($h['trade_name'] ?? ''),
            'TIN'        => (string) ($h['tin'] ?? ''),
            'Street'     => (string) ($h['address'] ?? ''),
            'ReportType' => $title,
            'DateFrom'   => $saved['from'],
            'DateTo'     => $saved['to'],
        ];

        $template = $this->template('SalesPurchase_Journal.xlsx');
        $ss = is_file($template)
            ? $this->fillTemplate($template, [
                'a' => array_combine(array_map(fn ($n) => 'cap' . $n, range(1, 15)), $caps),
                'm' => $master,
            ], $data)
            : $this->bookReportSheet($caps, $data, $master);

        $who = $request->user()?->username ?? $this->addedByFor($request) ?? 'report';

        if ($format === 'pdf') {
            $pdf = $this->toPdf($ss);
            return response()->download($pdf, "{$reportType}-{$who}.pdf", ['Content-Type' => 'application/pdf'], 'inline')
                ->deleteFileAfterSend(true);
        }

        $xlsx = $this->tempFile('xlsx');
        (new Xlsx($ss))->save($xlsx);
        $ss->disconnectWorksheets();

        return response()->download($xlsx, "{$reportType}-{$who}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    private function bookReportKey(Request $request, string $token): string
    {
        $u = $request->user();
        return 'print:book:' . ($u ? class_basename($u) . ':' . $u->getKey() : 'guest') . ':' . preg_replace('/\W/', '', $token);
    }

    /** no template: the report as on screen */
    private function bookReportSheet(array $caps, array $data, array $master): Spreadsheet
    {
        $ss = new Spreadsheet();
        $sh = $ss->getActiveSheet();
        $sh->setTitle($master['ReportType']);
        $last = 'O';

        $r = 1;
        foreach ([$master['ClientName'], $master['TIN'], $master['Street'], $master['ReportType'], "From : {$master['DateFrom']} To {$master['DateTo']}"] as $i => $t) {
            $sh->setCellValueExplicit("A{$r}", (string) $t, DataType::TYPE_STRING);
            $sh->mergeCells("A{$r}:{$last}{$r}");
            $sh->getStyle("A{$r}")->getAlignment()->setHorizontal('center');
            if ($i === 0 || $i === 3) $sh->getStyle("A{$r}")->getFont()->setBold(true)->setSize($i === 0 ? 14 : 12);
            $r++;
        }
        $r++;

        $head = $r;
        foreach ($caps as $c => $t) $sh->setCellValueExplicit(Coordinate::stringFromColumnIndex($c + 1) . $r, $t, DataType::TYPE_STRING);
        $sh->getStyle("A{$r}:{$last}{$r}")->applyFromArray([
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D4ED8']],
            'alignment' => ['wrapText' => true, 'vertical' => 'center'],
        ]);
        $r++;

        if (count($data) === 1) {                                     // only the Total line
            $sh->setCellValue("A{$r}", 'No records for this period.');
            $sh->mergeCells("A{$r}:{$last}{$r}");
            $r++;
        }
        foreach ($data as $line) {
            foreach ($line as $c => $val) {
                $cell = Coordinate::stringFromColumnIndex($c + 1) . $r;
                if (is_float($val) || is_int($val)) $sh->setCellValue($cell, $val);
                elseif ($val !== '') $sh->setCellValueExplicit($cell, (string) $val, DataType::TYPE_STRING);
            }
            $r++;
        }
        $end = $r - 1;

        $sh->getStyle("A{$end}:{$last}{$end}")->applyFromArray([
            'font'    => ['bold' => true],
            'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF2FF']],
            'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN], 'bottom' => ['borderStyle' => Border::BORDER_DOUBLE]],
        ]);
        $sh->getStyle("G" . ($head + 1) . ":{$last}{$end}")->getNumberFormat()->setFormatCode('#,##0.00;(#,##0.00)');
        $sh->getStyle("G{$head}:{$last}{$end}")->getAlignment()->setHorizontal('right');
        $sh->getStyle("H{$head}:H{$end}")->getAlignment()->setHorizontal('center');
        $sh->getStyle("A{$head}:{$last}{$end}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');

        foreach (['A' => 6, 'B' => 12, 'C' => 15, 'D' => 30, 'E' => 16, 'F' => 26, 'H' => 9, 'I' => 9] as $col => $w) {
            $sh->getColumnDimension($col)->setWidth($w);
        }
        foreach (['G', 'J', 'K', 'L', 'M', 'N', 'O'] as $col) $sh->getColumnDimension($col)->setWidth(14);
        $sh->freezePane('A' . ($head + 1));
        $sh->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        $sh->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($head, $head);
        return $ss;
    }
    /* ======================= Books & Ledger → Ledgers print =======================
       General Ledger: Print ▾ Download XLSX / PDF   ·   Summary / Customer / Vendor Ledger: Print (XLSX)
       Summary Ledger template SummaryLedger.xlsx: [b.data1] … [b.data14], [m.Period] = "FOR THE PERIOD 01/01/2026 - 12/31/2026" */
    // kind → [title, old template, file name, first money column (0-based)]
    private const LEDGER_PRINTS = [
        'general'  => ['General Ledger',  'GeneralLedger.xlsx',  'GeneralLedger',  6],
        'customer' => ['Customer Ledger', 'GeneralLedger.xlsx',  'CustomerLedger', 6],   // old Customer / Vendor Ledger used GeneralLedger.xlsx too
        'vendor'   => ['Vendor Ledger',   'GeneralLedger.xlsx',  'VendorLedger',   6],
        'summary'  => ['Summary Ledger',  'SummaryLedger.xlsx',  'SummaryLedger',  1],
    ];
    private const LEDGER_KINDS = ['row', 'begin', 'change', 'ending', 'gap'];

    /* POST /api/print/ledger — the rows on screen (old ajax/print_general_ledger.php) → { token } */
    public function ledgerPrepare(Request $request)
    {
        $d = $request->validate([
            'kind'     => ['required', 'in:' . implode(',', array_keys(self::LEDGER_PRINTS))],
            'period'   => ['nullable', 'string', 'max:80'],
            'party'    => ['nullable', 'string', 'max:200'],
            'branch'   => ['nullable', 'string', 'max:20'],
            'rows'     => ['present', 'array', 'max:50000'],
            'rows.*.k' => ['nullable', 'in:' . implode(',', self::LEDGER_KINDS)],
            'rows.*.c' => ['present', 'array', 'max:14'],
        ]);

        $rows = array_map(fn ($r) => [
            'k' => $r['k'] ?? 'row',
            'c' => array_map(fn ($v) => is_int($v) || is_float($v) ? (float) $v : mb_substr((string) ($v ?? ''), 0, 250), array_values($r['c'])),
        ], $d['rows']);

        $token = Str::random(32);
        Cache::put($this->ledgerKey($request, $token), [
            'kind'   => $d['kind'],
            'period' => $d['period'] ?? '',
            'party'  => $d['party'] ?? '',
            'branch' => $d['branch'] ?? 'current',
            'rows'   => $rows,
        ], now()->addMinutes(10));

        return response()->json(['token' => $token]);
    }

    /* GET /api/print/ledger/{token}?format=xlsx|pdf — old merge.php with GeneralLedger.xlsx */
    public function ledgerPrint(Request $request, string $token)
    {
        $format = $request->query('format') === 'pdf' ? 'pdf' : 'xlsx';
        $saved = Cache::pull($this->ledgerKey($request, $token));
        abort_if(!$saved, 404, 'This print has expired. Press Print again.');

        [$title, $templateName, $fileBase, $moneyFrom] = self::LEDGER_PRINTS[$saved['kind']];
        $caps = $saved['kind'] === 'summary'
            ? ['Account Title', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December', 'Total']
            : ['Account ID', 'Account Description', 'Date', 'Reference', 'Jrnl', 'Trans Description', 'Debit Amount', 'Credit Amount', 'Balance'];

        [, $account] = $this->journalScope($request, $saved['branch']);
        $h = $this->companyHeader($account) ?? [];
        $master = [
            'ClientName' => (string) ($h['trade_name'] ?? ''),
            'TradeName'  => (string) ($h['trade_name'] ?? ''),
            'TIN'        => (string) ($h['tin'] ?? ''),
            'Address'    => (string) ($h['address'] ?? ''),
            'MainBranch' => strtoupper((string) ($account->branch_type ?? '')),
            'Title'      => $title,
            'Period'     => $saved['period'],
            'Party'      => $saved['party'],
        ];

        $template = $this->template($templateName);
        $ss = is_file($template)
            ? $this->fillTemplate($template, [
                'a' => array_combine(array_map(fn ($n) => 'cap' . $n, range(1, count($caps))), $caps),
                'm' => $master,
            ], array_column($saved['rows'], 'c'))
            : $this->ledgerSheet($caps, $saved['rows'], $master, $moneyFrom);

        $who = $request->user()?->username ?? $this->addedByFor($request) ?? 'report';

        if ($format === 'pdf') {
            $pdf = $this->toPdf($ss);
            return response()->download($pdf, "{$fileBase}-{$who}.pdf", ['Content-Type' => 'application/pdf'], 'inline')
                ->deleteFileAfterSend(true);
        }

        $xlsx = $this->tempFile('xlsx');
        (new Xlsx($ss))->save($xlsx);
        $ss->disconnectWorksheets();

        return response()->download($xlsx, "{$fileBase}-{$who}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    private function ledgerKey(Request $request, string $token): string
    {
        $u = $request->user();
        return 'print:ledger:' . ($u ? class_basename($u) . ':' . $u->getKey() : 'guest') . ':' . preg_replace('/\W/', '', $token);
    }

    /** no template: the ledger as on screen */
    private function ledgerSheet(array $caps, array $rows, array $master, int $moneyFrom): Spreadsheet
    {
        $ss = new Spreadsheet();
        $sh = $ss->getActiveSheet();
        $sh->setTitle($master['Title']);
        $n = count($caps);
        $last = Coordinate::stringFromColumnIndex($n);
        $fm = Coordinate::stringFromColumnIndex($moneyFrom + 1);

        $r = 1;
        $lines = array_filter([$master['TradeName'], $master['TIN'], $master['Title'],
            $master['Party'] ? (str_starts_with($master['Title'], 'Customer') ? 'Customer: ' : 'Vendor: ') . $master['Party'] : '',
            $master['Period']]);
        foreach (array_values($lines) as $i => $t) {
            $sh->setCellValueExplicit("A{$r}", (string) $t, DataType::TYPE_STRING);
            $sh->mergeCells("A{$r}:{$last}{$r}");
            $sh->getStyle("A{$r}")->getAlignment()->setHorizontal('center');
            if ($i === 0 || $t === $master['Title']) $sh->getStyle("A{$r}")->getFont()->setBold(true)->setSize($i === 0 ? 14 : 12);
            $r++;
        }
        $r++;

        $head = $r;
        foreach ($caps as $c => $t) $sh->setCellValueExplicit(Coordinate::stringFromColumnIndex($c + 1) . $r, $t, DataType::TYPE_STRING);
        $sh->getStyle("A{$r}:{$last}{$r}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D4ED8']],
        ]);
        $sh->getStyle("{$fm}{$r}:{$last}{$r}")->getAlignment()->setHorizontal('right');
        $r++;

        if (!$rows) {
            $sh->setCellValue("A{$r}", 'No entries for this period.');
            $sh->mergeCells("A{$r}:{$last}{$r}");
            $r++;
        }
        foreach ($rows as $row) {
            foreach ($row['c'] as $c => $val) {
                $cell = Coordinate::stringFromColumnIndex($c + 1) . $r;
                if (is_float($val) || is_int($val)) $sh->setCellValue($cell, $val);
                elseif ($val !== '') $sh->setCellValueExplicit($cell, (string) $val, DataType::TYPE_STRING);
            }
            $rr = "A{$r}:{$last}{$r}";
            if ($row['k'] === 'begin') $sh->getStyle($rr)->getFont()->setItalic(true);
            if ($row['k'] === 'change') $sh->getStyle("{$fm}{$r}:{$last}{$r}")->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN);
            if ($row['k'] === 'ending') {
                $sh->getStyle($rr)->getFont()->setBold(true);
                $sh->getStyle("{$last}{$r}")->getBorders()->getBottom()->setBorderStyle(Border::BORDER_DOUBLE);
            }
            $r++;
        }
        $end = $r - 1;

        $sh->getStyle("{$fm}" . ($head + 1) . ":{$last}{$end}")->getNumberFormat()->setFormatCode('#,##0.00;(#,##0.00)');
        $sh->getStyle("{$fm}" . ($head + 1) . ":{$last}{$end}")->getAlignment()->setHorizontal('right');

        if ($moneyFrom === 1) {                                         // Summary Ledger
            $sh->getColumnDimension('A')->setWidth(38);
            for ($c = 2; $c <= $n; $c++) $sh->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setWidth(14);
            $sh->getStyle("{$last}" . ($head + 1) . ":{$last}{$end}")->getFont()->setBold(true);
            $sh->freezePane('B' . ($head + 1));
        } else {
            foreach (['A' => 11, 'B' => 30, 'C' => 12, 'D' => 18, 'E' => 7, 'F' => 40, 'G' => 15, 'H' => 15, 'I' => 15] as $col => $w) {
                $sh->getColumnDimension($col)->setWidth($w);
            }
            $sh->freezePane('A' . ($head + 1));
        }
        $sh->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        $sh->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($head, $head);
        return $ss;
    }
/* ======================= Financial Reports → Consolidated Report (Detailed) print =======================
       old: table rows → tbl2_consolidated_report (Tag, Data_1 … Data_12) → merge.php + ConsolidatedReport.xlsx ([b.data1] … [b.data13])
       now: rows kept 10 minutes in the cache instead of a table */

    /* POST /api/print/consolidated — the table on screen → { token } */
    public function consolidatedPrepare(Request $request)
    {
        $d = $request->validate([
            'from'     => ['required', 'date_format:Y-m'],
            'to'       => ['required', 'date_format:Y-m'],
            'range'    => ['nullable', 'string', 'max:60'],
            'rows'     => ['required', 'array', 'min:1', 'max:500'],
            'rows.*.k' => ['nullable', 'in:head,row,total'],
            'rows.*.c' => ['required', 'array', 'max:200'],
        ]);

        $rows = array_map(fn ($r) => [
            'k' => $r['k'] ?? 'row',
            'c' => array_map(fn ($v) => is_int($v) || is_float($v) ? (float) $v : mb_substr((string) ($v ?? ''), 0, 250), array_values($r['c'])),
        ], $d['rows']);

        $token = Str::random(32);
        Cache::put($this->consolidatedKey($request, $token), [
            'rows'  => $rows,
            'range' => $d['range'] ?: $this->esPeriodText($d['from'], $d['to']),
        ], now()->addMinutes(10));

        return response()->json(['token' => $token]);
    }

    /* GET /api/print/consolidated/{token} → Consolidated_Report-{Username}.xlsx */
    public function consolidatedPrint(Request $request, string $token)
    {
        $saved = Cache::pull($this->consolidatedKey($request, $token));
        abort_if(!$saved, 404, 'This print has expired. Press Print again.');

        $template = $this->template('ConsolidatedReport.xlsx');
        if (is_file($template)) {
            [, $account] = $this->journalScope($request, 'current');
            $h = $this->companyHeader($account) ?? [];
            $ss = $this->fillTemplate($template, ['m' => [
                'ClientName' => (string) ($h['trade_name'] ?? ''), 'TradeName' => 'Consolidated Report (Detailed)',
                'TIN' => (string) ($h['tin'] ?? ''), 'RDateRange' => $saved['range'],
            ]], array_column($saved['rows'], 'c'));
        } else {
            [, $account] = $this->journalScope($request, 'current');
            $h = $this->companyHeader($account) ?? [];
            $ss = $this->consolidatedSheet($saved['rows'], (string) ($h['tin'] ?? ''), $saved['range']);
        }

        $who = $request->user()?->username ?? $this->addedByFor($request) ?? 'report';
        $xlsx = $this->tempFile('xlsx');
        (new Xlsx($ss))->save($xlsx);
        $ss->disconnectWorksheets();

        return response()->download($xlsx, "Consolidated_Report-{$who}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    private function consolidatedKey(Request $request, string $token): string
    {
        $u = $request->user();
        return 'print:cons:' . ($u ? class_basename($u) . ':' . $u->getKey() : 'guest') . ':' . preg_replace('/\W/', '', $token);
    }

    /** no template: the report as on screen */
    private function consolidatedSheet(array $rows, string $tin, string $range): Spreadsheet
    {
        $ss = new Spreadsheet();
        $sh = $ss->getActiveSheet();
        $sh->setTitle('Consolidated Report');
        $n = max(2, max(array_map(fn ($r) => count($r['c']), $rows)));
        $last = Coordinate::stringFromColumnIndex($n);

        $r = 1;
        foreach (['Consolidated Report (Detailed)', 'TIN : ' . ($tin ?: '—'), 'Date : ' . $range] as $i => $t) {
            $sh->setCellValueExplicit("A{$r}", $t, DataType::TYPE_STRING);
            $sh->mergeCells("A{$r}:{$last}{$r}");
            $sh->getStyle("A{$r}")->getAlignment()->setHorizontal('center');
            if ($i === 0) $sh->getStyle("A{$r}")->getFont()->setBold(true)->setSize(14);
            $r++;
        }
        $r++;

        $first = $r;
        foreach ($rows as $row) {
            foreach ($row['c'] as $c => $val) {
                $cell = Coordinate::stringFromColumnIndex($c + 1) . $r;
                if (is_float($val) || is_int($val)) $sh->setCellValue($cell, $val);
                else $sh->setCellValueExplicit($cell, (string) $val, DataType::TYPE_STRING);
            }
            $rr = "A{$r}:{$last}{$r}";
            if ($row['k'] === 'head') {
                $sh->getStyle($rr)->applyFromArray([
                    'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D4ED8']],
                    'alignment' => ['wrapText' => true, 'vertical' => 'center'],
                ]);
                $sh->getStyle("B{$r}:{$last}{$r}")->getAlignment()->setHorizontal('right');
            } elseif ($row['k'] === 'total') {
                $sh->getStyle($rr)->applyFromArray([
                    'font'    => ['bold' => true],
                    'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF2FF']],
                    'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN], 'bottom' => ['borderStyle' => Border::BORDER_DOUBLE]],
                ]);
            }
            $r++;
        }
        $end = $r - 1;

        $sh->getStyle("B" . ($first + 1) . ":{$last}{$end}")->getNumberFormat()->setFormatCode('#,##0.00;(#,##0.00)');
        $sh->getStyle("{$last}{$first}:{$last}{$end}")->getFont()->setBold(true);
        $sh->getStyle("A{$first}:{$last}{$end}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
        $sh->getColumnDimension('A')->setWidth(18);
        for ($c = 2; $c <= $n; $c++) $sh->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setWidth(16);
        $sh->freezePane('B' . ($first + 1));
        $sh->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        return $ss;
    }

    /* ======================= Financial Reports → Trial Balance print (old Print ▾ Download XLSX / Download PDF) =======================
       old: TrialBalance.xlsx, [b.data1] Account ID · [b.data2] Account Description · [b.data3] Debit · [b.data4] Credit
       GET /api/print/trial-balance?filter_type=DM&from=2026-01&to=2026-09&account_code=&branch=current&format=xlsx|pdf */
    public function trialBalancePrint(Request $request)
    {
        $format = $request->query('format') === 'pdf' ? 'pdf' : 'xlsx';

        // same rows as the screen (ReportController::trialBalance validates the filters)
        $v = $this->trialBalance($request)->getData(true);
        $rows = $v['rows'] ?? [];

        $data = [];
        $td = 0.0;
        $tc = 0.0;
        foreach ($rows as $r) {
            $debit = round((float) ($r['debit'] ?? 0), 2);
            $credit = round((float) ($r['credit'] ?? 0), 2);
            $data[] = [(string) ($r['account_code'] ?? ''), (string) ($r['account_name'] ?? ''), $debit ?: '', $credit ?: ''];
            $td += $debit;
            $tc += $credit;
        }
        $data[] = ['', 'Total', round($td, 2), round($tc, 2)];               // old PDF total line

        $from = (string) $request->query('from');
        $to = (string) ($request->query('to') ?: $from);
        $company = $v['company'] ?? [];
        $master = [
            'TradeName' => (string) ($company['trade_name'] ?? ''),
            'TIN'       => (string) ($company['tin'] ?? ''),
            'Date'      => "{$from} to {$to}",
            'DateFrom'  => $from,
            'DateTo'    => $to,
        ];

        $template = $this->template('TrialBalance.xlsx');
        $ss = is_file($template)
            ? $this->fillTemplate($template, ['m' => $master], $data)
            : $this->trialBalanceSheet($data, $master);

        $who = $request->user()?->username ?? $this->addedByFor($request) ?? 'report';

        if ($format === 'pdf') {
            $pdf = $this->toPdf($ss);
            return response()->download($pdf, "TrialBalance-{$who}.pdf", ['Content-Type' => 'application/pdf'], 'inline')
                ->deleteFileAfterSend(true);
        }

        $xlsx = $this->tempFile('xlsx');
        (new Xlsx($ss))->save($xlsx);
        $ss->disconnectWorksheets();

        return response()->download($xlsx, "TrialBalance-{$who}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /** no template: the trial balance as on screen */
    private function trialBalanceSheet(array $data, array $master): Spreadsheet
    {
        $ss = new Spreadsheet();
        $sh = $ss->getActiveSheet();
        $sh->setTitle('Trial Balance');

        $r = 1;
        foreach ([$master['TradeName'], 'General Ledger Trial Balance', "For the Period From {$master['Date']}"] as $i => $t) {
            $sh->setCellValueExplicit("A{$r}", (string) $t, DataType::TYPE_STRING);
            $sh->mergeCells("A{$r}:D{$r}");
            $sh->getStyle("A{$r}")->getAlignment()->setHorizontal('center');
            if ($i < 2) $sh->getStyle("A{$r}")->getFont()->setBold(true)->setSize($i === 0 ? 14 : 12);
            $r++;
        }
        $r++;

        $head = $r;
        foreach (['Account ID', 'Account Description', 'Debit Amount', 'Credit Amount'] as $c => $t) {
            $sh->setCellValueExplicit(Coordinate::stringFromColumnIndex($c + 1) . $r, $t, DataType::TYPE_STRING);
        }
        $sh->getStyle("A{$r}:D{$r}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D4ED8']],
        ]);
        $sh->getStyle("C{$r}:D{$r}")->getAlignment()->setHorizontal('right');
        $r++;

        if (count($data) === 1) {                                     // only the Total line
            $sh->setCellValue("A{$r}", 'No entries for this period.');
            $sh->mergeCells("A{$r}:D{$r}");
            $r++;
        }
        foreach ($data as $line) {
            foreach ($line as $c => $val) {
                $cell = Coordinate::stringFromColumnIndex($c + 1) . $r;
                if (is_float($val) || is_int($val)) $sh->setCellValue($cell, $val);
                elseif ($val !== '') $sh->setCellValueExplicit($cell, (string) $val, DataType::TYPE_STRING);
            }
            $r++;
        }
        $end = $r - 1;

        $sh->getStyle("A{$end}:D{$end}")->applyFromArray([
            'font'    => ['bold' => true],
            'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF2FF']],
            'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN], 'bottom' => ['borderStyle' => Border::BORDER_DOUBLE]],
        ]);
        $sh->getStyle("C" . ($head + 1) . ":D{$end}")->getNumberFormat()->setFormatCode('#,##0.00;(#,##0.00)');
        $sh->getStyle("C" . ($head + 1) . ":D{$end}")->getAlignment()->setHorizontal('right');
        $sh->getStyle("A{$head}:D{$end}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
        foreach (['A' => 14, 'B' => 48, 'C' => 18, 'D' => 18] as $col => $w) $sh->getColumnDimension($col)->setWidth($w);
        $sh->freezePane('A' . ($head + 1));
        $sh->getPageSetup()->setOrientation(PageSetup::ORIENTATION_PORTRAIT)->setFitToWidth(1)->setFitToHeight(0);
        $sh->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($head, $head);
        return $ss;
    }
/* ======================= Financial Reports → Working Trial Balance print (Print ▾ Download XLSX / Download PDF) =======================
       GET /api/print/working-trial-balance?year=2026&branch=current&format=xlsx|pdf
       Optional template resources/report-templates/WorkingTrialBalance.xlsx: [b.data1] … [b.data15] repeats per line */
    private const WTB_SECTIONS = ['ASSET', 'LIABILITIES', 'OWNERS EQUITY', 'REVENUE', 'COS', 'EXPENSES', 'OTHER INCOME', 'OTHER EXPENSE', 'OTHER'];

    public function workingTrialBalancePrint(Request $request)
    {
        $format = $request->query('format') === 'pdf' ? 'pdf' : 'xlsx';

        // same rows as the screen (incl. the typed Beg. Balances / Adjusting Entries)
        $v = $this->workingTrialBalance($request)->getData(true);
        $year = (string) ($v['year'] ?? $request->query('year'));

        $bySec = [];
        foreach ($v['rows'] ?? [] as $r) $bySec[$r['section'] ?? 'OTHER'][] = $r;

        // lines: k = sec | row | total | net ; c = 15 cells (Account Titles + 14 amounts)
        $lines = [];
        $T = array_fill(0, 14, 0.0);
        $isNet = 0.0;
        foreach (self::WTB_SECTIONS as $sec) {
            if (empty($bySec[$sec])) continue;
            $lines[] = ['k' => 'sec', 'c' => [$sec]];
            foreach ($bySec[$sec] as $r) {
                $begD = (float) $r['beg_debit'];  $begC = (float) $r['beg_credit'];
                $datD = (float) $r['data_debit']; $datC = (float) $r['data_credit'];
                $adjD = (float) $r['adj_debit'];  $adjC = (float) $r['adj_credit'];
                $endD = $begD + $datD;  $endC = $begC + $datC;
                $fendD = $endD + $adjD; $fendC = $endC + $adjC;
                $fclose = $fendD - $fendC;
                $is = ($r['statement'] ?? '') === 'IS' ? abs($fclose) : null;
                $bs = ($r['statement'] ?? '') === 'BS' ? abs($fclose) : null;
                if (($r['statement'] ?? '') === 'IS') $isNet += -$fclose;

                $vals = [$begD, $begC, $datD, $datC, $endD, $endC, $endD - $endC, $adjD, $adjC, $fendD, $fendC, $fclose, $is, $bs];
                foreach ($vals as $i => $x) $T[$i] += (float) $x;
                $lines[] = ['k' => 'row', 'c' => array_merge([(string) $r['account_name']], array_map(fn ($x) => $x === null ? '-' : round($x, 2), $vals))];
            }
        }
        $T[6] = $T[4] - $T[5];                                         // TOTAL closing = End D − End C
        $T[11] = $T[9] - $T[10];                                       // TOTAL final closing
        $lines[] = ['k' => 'total', 'c' => array_merge(['TOTAL'], array_map(fn ($x) => round($x, 2), $T))];
        $lines[] = ['k' => 'net', 'c' => array_merge(['Net Income / (Loss)'], array_fill(0, 12, ''), [round($isNet, 2), round(-$isNet, 2)])];

        $company = $v['company'] ?? [];
        $template = $this->template('WorkingTrialBalance.xlsx');
        $ss = is_file($template)
            ? $this->fillTemplate($template, ['m' => [
                'TradeName' => (string) ($company['trade_name'] ?? ''), 'TIN' => (string) ($company['tin'] ?? ''), 'Year' => $year,
            ]], array_column($lines, 'c'))
            : $this->wtbSheet($lines, (string) ($company['trade_name'] ?? ''), $year);

        $who = $request->user()?->username ?? $this->addedByFor($request) ?? 'report';

        if ($format === 'pdf') {
            $pdf = $this->toPdf($ss);
            return response()->download($pdf, "WorkingTrialBalance-{$who}.pdf", ['Content-Type' => 'application/pdf'], 'inline')
                ->deleteFileAfterSend(true);
        }

        $xlsx = $this->tempFile('xlsx');
        (new Xlsx($ss))->save($xlsx);
        $ss->disconnectWorksheets();

        return response()->download($xlsx, "WorkingTrialBalance-{$who}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /** no template: the grid as on screen (3 header rows, sections, TOTAL, Net Income) */
    private function wtbSheet(array $lines, string $tradeName, string $year): Spreadsheet
    {
        $ss = new Spreadsheet();
        $sh = $ss->getActiveSheet();
        $sh->setTitle('Working Trial Balance');
        $blue = '1D4ED8';

        foreach ([$tradeName, 'Working Trial Balance', "Year {$year}"] as $i => $t) {
            $r = $i + 1;
            $sh->setCellValueExplicit("A{$r}", $t, DataType::TYPE_STRING);
            $sh->mergeCells("A{$r}:O{$r}");
            $sh->getStyle("A{$r}")->getAlignment()->setHorizontal('center');
            if ($i < 2) $sh->getStyle("A{$r}")->getFont()->setBold(true)->setSize($i === 0 ? 14 : 12);
        }

        // header (rows 5–7) like the screen
        $h = 5;
        $sh->setCellValue("A{$h}", 'ACCOUNT TITLES');
        $sh->mergeCells("A{$h}:A" . ($h + 2));
        $sh->setCellValue("B{$h}", $year);
        $sh->mergeCells("B{$h}:O{$h}");
        $groups = [['B', 'C', 'BEG. BALANCES'], ['D', 'E', "DATA-{$year}"], ['F', 'G', 'END. BALANCES'],
            ['I', 'J', 'ADJUSTING ENTRIES'], ['K', 'L', 'FINAL END. BALANCES']];
        foreach ($groups as [$a, $b, $t]) {
            $sh->setCellValue("{$a}" . ($h + 1), $t);
            $sh->mergeCells("{$a}" . ($h + 1) . ":{$b}" . ($h + 1));
            $sh->setCellValue("{$a}" . ($h + 2), 'DEBIT');
            $sh->setCellValue("{$b}" . ($h + 2), 'CREDIT');
        }
        foreach (['H' => "CLOSING BALANCE\nDEBIT (CREDIT)", 'M' => "FINAL CLOSING\nDEBIT (CREDIT)", 'N' => 'INCOME STATEMENT', 'O' => 'BALANCE SHEET'] as $col => $t) {
            $sh->setCellValue("{$col}" . ($h + 1), $t);
            $sh->mergeCells("{$col}" . ($h + 1) . ":{$col}" . ($h + 2));
        }
        $sh->getStyle("A{$h}:O" . ($h + 2))->applyFromArray([
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 9],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $blue]],
            'alignment' => ['horizontal' => 'center', 'vertical' => 'center', 'wrapText' => true],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'FFFFFF']]],
        ]);
        $sh->getRowDimension($h + 1)->setRowHeight(26);

        $r = $h + 3;
        $first = $r;
        foreach ($lines as $line) {
            foreach ($line['c'] as $c => $val) {
                $cell = Coordinate::stringFromColumnIndex($c + 1) . $r;
                if (is_float($val) || is_int($val)) $sh->setCellValue($cell, $val);
                elseif ($val !== '') $sh->setCellValueExplicit($cell, (string) $val, DataType::TYPE_STRING);
            }
            $rr = "A{$r}:O{$r}";
            if ($line['k'] === 'sec') {
                $sh->mergeCells($rr);
                $sh->getStyle($rr)->getFont()->setBold(true)->getColor()->setRGB($blue);
            } elseif ($line['k'] === 'row') {
                $sh->getStyle("A{$r}")->getAlignment()->setIndent(2);
            } elseif ($line['k'] === 'total') {
                $sh->getStyle($rr)->getFont()->setBold(true);
                $sh->getStyle($rr)->getBorders()->getTop()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB($blue);
            } elseif ($line['k'] === 'net') {
                $sh->getStyle($rr)->getFont()->setBold(true)->getColor()->setRGB('00AB55');
            }
            $r++;
        }
        $end = $r - 1;

        $sh->getStyle("B{$first}:O{$end}")->getNumberFormat()->setFormatCode('#,##0.00;(#,##0.00);"-"');
        $sh->getStyle("B{$first}:O{$end}")->getAlignment()->setHorizontal('right');
        $sh->getStyle("A{$first}:O{$end}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
        $sh->getColumnDimension('A')->setWidth(38);
        foreach (range('B', 'O') as $col) $sh->getColumnDimension($col)->setWidth(14);
        $sh->freezePane('B' . $first);
        $sh->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        $sh->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($h, $h + 2);
        return $ss;
    }
/* ======================= Other → Transactions print (old Print: table rows → merge.php + Transactions.xlsx, [b.data1] … [b.data34]) ======================= */

    /* POST /api/print/transactions — the lines on screen (after the column filters / quick search) → { token } */
    public function transactionsPrepare(Request $request)
    {
        $d = $request->validate([
            'type'   => ['required', 'in:purchase,sales,expense'],
            'from'   => ['required', 'date_format:Y-m'],
            'to'     => ['required', 'date_format:Y-m'],
            'branch' => ['nullable', 'string', 'max:20'],
            'head'   => ['required', 'array', 'max:40'],
            'money'  => ['nullable', 'array', 'max:40'],                // 0-based columns that are amounts
            'rows'   => ['present', 'array', 'max:50000'],
            'rows.*' => ['array', 'max:40'],
            'total'  => ['nullable', 'array', 'max:40'],
            'merge'      => ['nullable', 'array', 'max:50000'],         // [[first row (0-based), how many rows], …] = one transaction
            'merge.*'    => ['array', 'size:2'],
            'merge_cols' => ['nullable', 'array', 'max:40'],            // 0-based columns merged per transaction (ATC / BIR2307)
        ]);

        $clean = fn ($r) => array_map(fn ($v) => is_int($v) || is_float($v) ? (float) $v : mb_substr((string) ($v ?? ''), 0, 500), array_values($r));

        $token = Str::random(32);
        Cache::put($this->transactionsKey($request, $token), [
            'type'   => $d['type'],
            'from'   => $d['from'],
            'to'     => $d['to'],
            'branch' => $d['branch'] ?? 'current',
            'head'   => array_map('strval', $d['head']),
            'money'  => array_map('intval', $d['money'] ?? []),
            'rows'   => array_map($clean, $d['rows']),
            'total'  => $clean($d['total'] ?? []),
            'merge'      => array_map(fn ($m) => [(int) $m[0], (int) $m[1]], $d['merge'] ?? []),
            'merge_cols' => array_map('intval', $d['merge_cols'] ?? []),
        ], now()->addMinutes(10));

        return response()->json(['token' => $token]);
    }

    /* GET /api/print/transactions/{token} → Transactions-{Username}.xlsx */
    public function transactionsPrint(Request $request, string $token)
    {
        $saved = Cache::pull($this->transactionsKey($request, $token));
        abort_if(!$saved, 404, 'This print has expired. Press Print again.');

        [, $account] = $this->journalScope($request, $saved['branch']);
        $h = $this->companyHeader($account) ?? [];
        $label = ['purchase' => 'Purchases', 'sales' => 'Sales', 'expense' => 'Expenses'][$saved['type']];
        $master = [
            'TradeName'     => (string) ($h['trade_name'] ?? ''),
            'TIN'           => (string) ($h['tin'] ?? ''),
            'DeclaredMonth' => $saved['from'],
            'DeclaredMonth2' => $saved['to'],
            'Type'          => $label,
        ];

        $data = $saved['rows'];
        if ($saved['total']) $data[] = $saved['total'];             // old: totals line at the end

        $template = $this->template('Transactions.xlsx');
        $at = null;                                                    // where the data rows start + which column each one is in
        $ss = is_file($template)
            ? $this->fillTemplate($template, ['m' => $master], $data, 'b', $at)
            : $this->transactionsSheet($saved['head'], $saved['money'], $saved['rows'], $saved['total'], $master, $at);

        // ATC / BIR2307 columns: one merged cell per transaction (same as on screen)
        if ($at && !empty($saved['merge']) && !empty($saved['merge_cols'])) {
            $sh = $ss->getSheet(0);
            foreach ($saved['merge'] as [$i, $n]) {
                if ($n < 2) continue;
                $top = $at['row'] + $i;
                $bottom = $top + $n - 1;
                foreach ($saved['merge_cols'] as $c) {
                    $col = $at['cols'][$c + 1] ?? null;
                    if (!$col) continue;
                    $sh->mergeCells("{$col}{$top}:{$col}{$bottom}");
                    $sh->getStyle("{$col}{$top}")->getAlignment()->setVertical('center');
                }
            }
        }

        $who = $request->user()?->username ?? $this->addedByFor($request) ?? 'report';
        $xlsx = $this->tempFile('xlsx');
        (new Xlsx($ss))->save($xlsx);
        $ss->disconnectWorksheets();

        return response()->download($xlsx, "Transactions-{$who}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    private function transactionsKey(Request $request, string $token): string
    {
        $u = $request->user();
        return 'print:tx:' . ($u ? class_basename($u) . ':' . $u->getKey() : 'guest') . ':' . preg_replace('/\W/', '', $token);
    }

    /** no template: the table as on screen */
    private function transactionsSheet(array $head, array $money, array $rows, array $total, array $master, ?array &$at = null): Spreadsheet
    {
        $ss = new Spreadsheet();
        $sh = $ss->getActiveSheet();
        $sh->setTitle('Transactions');
        $n = max(1, count($head));
        $last = Coordinate::stringFromColumnIndex($n);

        $r = 1;
        foreach ([$master['TradeName'], 'TIN : ' . $master['TIN'], "Transactions · {$master['Type']}", "Date : {$master['DeclaredMonth']} – {$master['DeclaredMonth2']}"] as $i => $t) {
            $sh->setCellValueExplicit("A{$r}", (string) $t, DataType::TYPE_STRING);
            if ($i === 0 || $i === 2) $sh->getStyle("A{$r}")->getFont()->setBold(true)->setSize($i === 0 ? 14 : 12);
            $r++;
        }
        $r++;

        $hr = $r;
        foreach ($head as $c => $t) $sh->setCellValueExplicit(Coordinate::stringFromColumnIndex($c + 1) . $r, $t, DataType::TYPE_STRING);
        $sh->getStyle("A{$r}:{$last}{$r}")->applyFromArray([
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D4ED8']],
            'alignment' => ['wrapText' => true, 'vertical' => 'center'],
        ]);
        $sh->getRowDimension($r)->setRowHeight(30);
        $r++;
        $at = ['row' => $r, 'cols' => array_combine(range(1, $n), array_map(fn ($i) => Coordinate::stringFromColumnIndex($i), range(1, $n)))];

        foreach ($rows as $line) {
            foreach ($line as $c => $val) {
                $cell = Coordinate::stringFromColumnIndex($c + 1) . $r;
                if (is_float($val) || is_int($val)) $sh->setCellValue($cell, $val);
                elseif ($val !== '') $sh->setCellValueExplicit($cell, (string) $val, DataType::TYPE_STRING);
            }
            $r++;
        }
        if ($total) {
            foreach ($total as $c => $val) {
                $cell = Coordinate::stringFromColumnIndex($c + 1) . $r;
                if (is_float($val) || is_int($val)) $sh->setCellValue($cell, $val);
                elseif ($val !== '') $sh->setCellValueExplicit($cell, (string) $val, DataType::TYPE_STRING);
            }
            $sh->getStyle("A{$r}:{$last}{$r}")->applyFromArray([
                'font'    => ['bold' => true],
                'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF2FF']],
                'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN], 'bottom' => ['borderStyle' => Border::BORDER_DOUBLE]],
            ]);
            $r++;
        }
        $end = max($hr, $r - 1);

        foreach ($money as $c) {
            $col = Coordinate::stringFromColumnIndex($c + 1);
            $sh->getStyle("{$col}" . ($hr + 1) . ":{$col}{$end}")->getNumberFormat()->setFormatCode('#,##0.00;(#,##0.00)');
            $sh->getStyle("{$col}{$hr}:{$col}{$end}")->getAlignment()->setHorizontal('right');
            $sh->getColumnDimension($col)->setWidth(15);
        }
        for ($c = 1; $c <= $n; $c++) {
            if (in_array($c - 1, $money, true)) continue;
            $sh->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setWidth(min(40, max(12, mb_strlen($head[$c - 1] ?? '') + 2)));
        }
        $sh->getStyle("A{$hr}:{$last}{$end}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
        $sh->freezePane('B' . ($hr + 1));
        $sh->setAutoFilter("A{$hr}:{$last}" . max($hr, $end - ($total ? 1 : 0)));
        $sh->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        return $ss;
    }
/* ======================= Reports → VAT Summary (vat-clients) print =======================
       kind = list        : the client list on screen (Print ▾ XLSX / PDF)
       kind = ebir        : E-BIR table (old print_ebir.php + merge.php + EBIR.xlsx, [b.data1] …)  → EBIR-{UserID}.xlsx
       kind = undeclared  : undeclared Sales / Purchases / Expenses (old ReportToPDF → PDF preview)
       POST /api/print/vat-clients → { token }   ·   GET /api/print/vat-clients/{token} */
    public function vatClientsPrepare(Request $request)
    {
        $d = $request->validate([
            'kind'     => ['required', 'in:list,ebir,undeclared'],
            'format'   => ['nullable', 'in:xlsx,pdf'],
            'file'     => ['nullable', 'string', 'max:120'],
            'sheet'    => ['nullable', 'string', 'max:31'],
            'title'    => ['nullable', 'array', 'max:8'],          // header lines above the table
            'title.*'  => ['nullable', 'string', 'max:300'],
            'company'  => ['nullable', 'array'],                   // ebir: name, tin, address
            'range'    => ['nullable', 'string', 'max:80'],
            'head'     => ['nullable', 'array', 'max:60'],
            'money'    => ['nullable', 'array', 'max:60'],          // 0-based amount columns
            'rows'     => ['present', 'array', 'max:50000'],
            'rows.*.k' => ['nullable', 'string', 'max:10'],          // head | row | sub | grand | less | total
            'rows.*.c' => ['present', 'array', 'max:60'],
            'adjusted' => ['nullable', 'boolean'],                   // ebir: "See adjustment" view (extra Adjustment column)
        ]);

        $clean = fn ($r) => array_map(fn ($v) => is_int($v) || is_float($v) ? (float) $v : mb_substr((string) ($v ?? ''), 0, 500), array_values($r));
        $token = Str::random(32);
        Cache::put($this->vatClientsKey($request, $token), [
            'kind'    => $d['kind'],
            'format'  => $d['format'] ?? 'xlsx',
            'file'    => preg_replace('/[^\w.-]+/', '-', $d['file'] ?? 'VAT-Summary'),
            'sheet'   => $d['sheet'] ?? 'Report',
            'title'   => array_values(array_filter(array_map('strval', $d['title'] ?? []), 'strlen')),
            'company' => array_map('strval', $d['company'] ?? []),
            'range'   => (string) ($d['range'] ?? ''),
            'head'    => array_map('strval', $d['head'] ?? []),
            'money'   => array_map('intval', $d['money'] ?? []),
            'rows'    => array_map(fn ($r) => ['k' => $r['k'] ?? 'row', 'c' => $clean($r['c'])], $d['rows']),
            'adjusted' => (bool) ($d['adjusted'] ?? false),
        ], now()->addMinutes(10));

        return response()->json(['token' => $token]);
    }

    public function vatClientsPrint(Request $request, string $token)
    {
        $s = Cache::pull($this->vatClientsKey($request, $token));
        abort_if(!$s, 404, 'This print has expired. Press Print again.');

        if ($s['kind'] === 'ebir') {
            // same as the 2550-M/Q Summary print: EBIR.xlsx template if you have it, else a clean sheet
            $template = $this->template('EBIR.xlsx');
            $ss = is_file($template) && empty($s['adjusted'])
                ? $this->ebirFromTemplate($template, array_column($s['rows'], 'c'))
                : $this->ebirSheet(array_column($s['rows'], 'c'), array_column($s['rows'], 'k'), $s['company'], $s['range']);
        } else {
            $ss = $this->vatClientsSheet($s);
        }

        if ($s['format'] === 'pdf') {
            $pdf = $this->toPdf($ss);
            return response()->download($pdf, "{$s['file']}.pdf", ['Content-Type' => 'application/pdf'], 'inline')
                ->deleteFileAfterSend(true);
        }

        $xlsx = $this->tempFile('xlsx');
        (new Xlsx($ss))->save($xlsx);
        $ss->disconnectWorksheets();

        return response()->download($xlsx, "{$s['file']}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    private function vatClientsKey(Request $request, string $token): string
    {
        $u = $request->user();
        return 'print:vatc:' . ($u ? class_basename($u) . ':' . $u->getKey() : 'guest') . ':' . preg_replace('/\W/', '', $token);
    }

    /** client list / undeclared list: title lines, blue header, rows, Total line */
    private function vatClientsSheet(array $s): Spreadsheet
    {
        $ss = new Spreadsheet();
        $sh = $ss->getActiveSheet();
        $sh->setTitle(substr(preg_replace('/[\\\\\/?*\[\]:]/', '-', $s['sheet']), 0, 31));
        $n = max(1, count($s['head']), ...array_map(fn ($r) => count($r['c']), $s['rows'] ?: [['c' => []]]));
        $last = Coordinate::stringFromColumnIndex($n);

        $r = 1;
        foreach ($s['title'] as $i => $t) {
            $sh->setCellValueExplicit("A{$r}", $t, DataType::TYPE_STRING);
            $sh->mergeCells("A{$r}:{$last}{$r}");
            $sh->getStyle("A{$r}")->getAlignment()->setHorizontal('center');
            if ($i === 0) $sh->getStyle("A{$r}")->getFont()->setBold(true)->setSize(14);
            $r++;
        }
        if ($s['title']) $r++;

        $hr = $r;
        foreach ($s['head'] as $c => $t) $sh->setCellValueExplicit(Coordinate::stringFromColumnIndex($c + 1) . $r, $t, DataType::TYPE_STRING);
        $sh->getStyle("A{$r}:{$last}{$r}")->applyFromArray([
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D4ED8']],
            'alignment' => ['wrapText' => true, 'vertical' => 'center'],
        ]);
        $r++;

        if (!$s['rows']) {
            $sh->setCellValue("A{$r}", 'No records.');
            $sh->mergeCells("A{$r}:{$last}{$r}");
            $r++;
        }
        foreach ($s['rows'] as $row) {
            foreach ($row['c'] as $c => $val) {
                $cell = Coordinate::stringFromColumnIndex($c + 1) . $r;
                if (is_float($val) || is_int($val)) $sh->setCellValue($cell, $val);
                elseif ($val !== '') $sh->setCellValueExplicit($cell, (string) $val, DataType::TYPE_STRING);
            }
            if (in_array($row['k'], ['total', 'grand'], true)) {
                $sh->getStyle("A{$r}:{$last}{$r}")->applyFromArray([
                    'font'    => ['bold' => true],
                    'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF2FF']],
                    'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN], 'bottom' => ['borderStyle' => Border::BORDER_DOUBLE]],
                ]);
            } elseif ($row['k'] === 'sub') {
                $sh->getStyle("A{$r}:{$last}{$r}")->getFont()->setItalic(true)->getColor()->setRGB('475569');
            }
            $r++;
        }
        $end = max($hr, $r - 1);

        foreach ($s['money'] as $c) {
            $col = Coordinate::stringFromColumnIndex($c + 1);
            $sh->getStyle("{$col}" . ($hr + 1) . ":{$col}{$end}")->getNumberFormat()->setFormatCode('#,##0.00;(#,##0.00);"-"');
            $sh->getStyle("{$col}{$hr}:{$col}{$end}")->getAlignment()->setHorizontal('right');
            $sh->getColumnDimension($col)->setWidth(14);
        }
        for ($c = 1; $c <= $n; $c++) {
            if (in_array($c - 1, $s['money'], true)) continue;
            $w = 8;
            foreach ($s['rows'] as $row) $w = max($w, min(40, mb_strlen((string) ($row['c'][$c - 1] ?? '')) + 2));
            $sh->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setWidth($w);
        }
        $sh->getStyle("A{$hr}:{$last}{$end}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
        $sh->freezePane('A' . ($hr + 1));
        $sh->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        $sh->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($hr, $hr);
        return $ss;
    }
/* ======================= Billing → SOA dashboard prints (old Print/ReportPHP/SOA.php + CSOA.php) =======================
       GET /api/billing/soa/{transNumber}/print/{type}?service_id=     → PDF (inline, shown in the print preview)
       type   SOA        account's unpaid PF SOAs up to this period        (payments: PF col type 1)
              C_SOA      all branches of the client, grouped by trade name (old CSOA.php)
              PT_SOA     this SOA only
              EO_SOA     account's unpaid EO SOAs up to this period        (payments: EO col type 4)
              C_EO_SOA   all branches of the client, EO
              PT_EO_SOA  this EO SOA only
              C_RETURN   all branches of the client, Returns               (payments: Return col type 2)
              SOA2       one service (Options → PRINT SOA / ITEM)
       Trans types on t_transaction: 1 Return (recurring) · 2 EO · 3 PF  (old qry_service TransTypeID)
       Templates (resources/templates): SOA_v2_fixed.odt · SOA_v2_fixed2.odt (SOA2) · SOA_v2_fixed_FINAL.odt (C_SOA) */
    // TransTypeID of a service = m_service_list.trans_type_id (old qry_service_v3: tbl_service_list.TransTypeID)
    //   3 PF (payments col 1) · 2 EO (col 4) · 1 Return (col 2)
    private const SOA_PRINTS = [
        //            title                               trans type  payment col  scope
        'SOA'       => ['STATEMENT OF ACCOUNT',            3,    1, 'account'],
        'C_SOA'     => ['STATEMENT OF ACCOUNT',            3,    1, 'client'],
        'PT_SOA'    => ['STATEMENT OF ACCOUNT',            3,    1, 'this'],
        'EO_SOA'    => ['STATEMENT OF ACCOUNT (EO)',       2,    4, 'account'],
        'C_EO_SOA'  => ['STATEMENT OF ACCOUNT (EO)',       2,    4, 'client'],
        'PT_EO_SOA' => ['STATEMENT OF ACCOUNT (EO)',       2,    4, 'this'],
        'C_RETURN'  => ['STATEMENT OF ACCOUNT (RETURN)',   1,    2, 'client'],
        'SOA2'      => ['STATEMENT OF ACCOUNT',            null, 1, 'service'],
    ];

    public function billingSoaPrint(Request $request, string $transNumber, string $type)
    {
        // any failure → readable message in the print preview (instead of a bare 500)
        try {
            return $this->billingSoaBuild($request, $transNumber, $type);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface | \Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            return response()->json([
                'message' => 'SOA print failed: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')',
            ], 422);
        }
    }

    private function billingSoaBuild(Request $request, string $transNumber, string $type)
    {
        $DB = \Illuminate\Support\Facades\DB::class;
        $type = strtoupper($type);
        abort_unless(isset(self::SOA_PRINTS[$type]), 404, 'Unknown report.');
        [$title, $transType, $colType, $scope] = self::SOA_PRINTS[$type];

        $t = $DB::table('t_transaction')->where('trans_number', $transNumber)->first();
        abort_if(!$t, 404, 'Please select transaction');
        $serviceId = $request->integer('service_id');
        abort_if($scope === 'service' && !$serviceId, 422, 'Pick the service to print.');

        $account = $DB::table('m_client_account')->where('id', $t->ca_id)->first();
        abort_if(!$account, 404, 'Client account not found.');
        $client = $DB::table('m_client')->where('client_num', $account->client_num)->first();

        /* ---------- which SOAs (old $WHERE: CANum / ClientNum, IsPaid = 0, AccPeriodNum <= this period) ---------- */
        $periodKey = function ($p) {                               // "OCTOBER 2026" → 202610 · EO-2026 / unknown → null
            $ts = strtotime('1 ' . trim((string) $p));
            return $ts ? (int) date('Ym', $ts) : null;
        };
        $upTo = $periodKey($t->service_period);

        if (in_array($scope, ['this', 'service'], true)) {
            $trans = collect([$t]);
        } else {
            $caids = $scope === 'client'
                ? $DB::table('m_client_account')->where('client_num', $account->client_num)->pluck('id')->all()
                : [$t->ca_id];
            // old: t.CANum / ca.ClientNum, t.IsPaid = 0, AccPeriodNum <= this period (the type is checked on the services)
            $trans = $DB::table('t_transaction')->whereIn('ca_id', $caids)
                ->where(fn ($q) => $q->where('is_paid', 0)->orWhereNull('is_paid'))
                ->get()
                ->filter(function ($x) use ($periodKey, $upTo) {
                    $k = $periodKey($x->service_period);
                    return $k === null || $upTo === null || $k <= $upTo;
                })
                ->values();
        }
        $transNos = $trans->pluck('trans_number')->filter()->unique()->values()->all();

        /* ---------- services (old qry_service: CalServiceFeeNet > 0, not void / cancelled) ---------- */
        $tradeCol = $this->billingCol('m_client_account', ['trade_name', 'business_name', 'name']);
        // old qry_service_v3: CalVAT, CalWH, CalServiceFeeGross, CalDiscountAmt, CalServiceFeeNet
        $c = fn (array $names, string $fallback = '0') => ($col = $this->billingCol('t_service', $names)) ? "COALESCE(S.{$col},0)" : $fallback;
        $tot   = $c(['total_service_fee']);
        $dVat  = $c(['d_vat']);
        $dWh   = $c(['d_witholding', 'd_withholding']);
        $sc    = $c(['d_less_sc']);
        $pwd   = $c(['d_less_pwd']);
        $sp    = $c(['d_less_sp']);
        $oth   = $c(['d_less_others']);
        $pct   = $c(['less_other_percentage', 'less_others_percentage']);
        $iVat  = $c(['inherited_vat']);
        $iWh   = $c(['inherited_wh']);
        $iDisc = $c(['inherited_discount_amount', 'inherited_discount_amt']);
        $calVat = "(CASE WHEN {$dVat} = 1 THEN CASE WHEN {$iVat} <> 0 THEN {$iVat} ELSE {$tot} * 0.12 END ELSE 0 END)";
        $calWh  = "(CASE WHEN {$dWh} = 1 THEN CASE WHEN {$iWh} <> 0 THEN {$iWh} ELSE {$tot} * 0.05 END ELSE 0 END)";
        $gross  = "({$tot} + {$calVat} - {$calWh})";
        $disc   = "(CASE WHEN ({$sc} = 1 OR {$pwd} = 1 OR {$sp} = 1 OR {$oth} = 1) THEN CASE WHEN {$iDisc} <> 0 THEN {$iDisc}"
            . " WHEN {$sc} = 1 THEN {$gross} * 0.20 WHEN {$pwd} = 1 THEN {$gross} * 0.20 WHEN {$sp} = 1 THEN {$gross} * 0.10"
            . " WHEN {$oth} = 1 THEN {$gross} * ({$pct} / 100) ELSE 0 END ELSE 0 END)";
        $net    = "({$gross} - {$disc})";
        $slType = $this->billingCol('m_service_list', ['trans_type_id']);
        $services = $transNos ? $DB::table('t_service as S')
            ->leftJoin('m_service_list as L', 'L.id', '=', 'S.ser_list_id')
            ->leftJoin('t_transaction as TR', 'TR.trans_number', '=', 'S.trans_number')        // qry_service_v3: tbl_transaction tr
            ->leftJoin('m_client_account as A', 'A.id', '=', 'TR.ca_id')                  // ca.CAID = tr.CANum (TradeName / Branch)
            ->whereIn('S.trans_number', $transNos)
            ->when($scope === 'service', fn ($q) => $q->where('S.id', $serviceId))
            ->when($transType && $slType, fn ($q) => $q->where("L.{$slType}", $transType))      // old: TransTypeID = 3 / 2 / 1
            ->whereNotIn($DB::raw('COALESCE(S.invoice_status_id, 0)'), [5, 9])
            ->whereRaw("{$net} > 0")
            ->get([
                'S.id', 'S.service_period', 'S.qty', 'S.service_fee', 'S.surcharge', 'S.less', 'TR.ca_id',
                $DB::raw("{$calVat} AS cal_vat"), $DB::raw("{$calWh} AS cal_wh"), $DB::raw("{$disc} AS cal_disc"), $DB::raw("{$net} AS net"),
                $DB::raw(($this->billingCol('t_service', ['note']) ? 'S.note' : "''") . ' AS note'),
                $DB::raw("COALESCE(NULLIF(L.name, ''), " . ($this->billingCol('t_service', ['service']) ? 'S.service' : "''") . ", '') AS service"),
                $DB::raw(($tradeCol ? "A.{$tradeCol}" : "''") . ' AS trade_name'), 'A.branch_code',
                $DB::raw(($this->billingCol('m_client_account', ['branch_type']) ? 'A.branch_type' : "''") . ' AS branch_type'),
            ]) : collect();
        // old: AND AccPeriodNum <= this period (the service's own period)
        if (!in_array($scope, ['this', 'service'], true)) {
            $services = $services->filter(fn ($s) => ($k = $periodKey($s->service_period)) === null || $upTo === null || $k <= $upTo);
        }
        $services = $services->sortBy(fn ($s) => [$periodKey($s->service_period) ?? 0, $s->id])->values();

        /* ---------- payments (old tbl_payment, col type per report, amount > 0) ---------- */
        $payments = $transNos ? $DB::table('t_payment as P')
            ->leftJoin('t_service as S', 'S.id', '=', 'P.service_id')
            ->leftJoin('m_service_list as L', 'L.id', '=', 'S.ser_list_id')
            ->leftJoin('m_payment_type as PT', 'PT.id', '=', 'P.payment_type_id')
            ->leftJoin('m_payment_receipt_type as RT', 'RT.id', '=', 'P.receipt_type_id')
            ->leftJoin('m_client_account as A', 'A.id', '=', 'P.ca_id')
            ->whereIn('P.trans_number', $transNos)
            ->where('P.payment_col_type_id', $colType)
            ->where('P.amount', '>', 0)
            ->where(fn ($q) => $q->whereNull('S.id')->orWhereNotIn($DB::raw('COALESCE(S.invoice_status_id, 0)'), [5, 9]))
            ->orderBy('P.payment_date')->orderBy('P.id')
            ->get(['P.*', $DB::raw("COALESCE(NULLIF(L.name, ''), " . ($this->billingCol('t_service', ['service']) ? 'S.service' : "''") . ", '') AS service"), $DB::raw('PT.name AS payment_type'),
                $DB::raw('RT.name AS receipt_type'), 'A.branch_code']) : collect();
        if ($scope !== 'this') {
            $payments = $payments->filter(fn ($p) => ($k = $periodKey($p->service_period ?? null)) === null || $upTo === null || $k <= $upTo)->values();
        }

        /* ---------- header (old: TaxPayer, Tradename, TIN, Address, SOANum, BillingPeriod) ---------- */
        $taxPayer = $this->billingClientName($client);
        $tradeName = $tradeCol ? (string) ($account->{$tradeCol} ?? '') : '';
        if (in_array($type, ['C_SOA', 'EO_SOA', 'C_EO_SOA'], true)) $tradeName = '';   // old SOA.php / CSOA.php
        $soaNo = $type === 'C_EO_SOA' ? '' : (string) $t->trans_number;
        $billingPeriod = (string) $t->service_period;              // old: the selected service period (POST BillingPeriod)
        $printNo = $this->billingPrintCount((string) $t->trans_number);

        $totalCharges = round((float) $services->sum('net'), 2);
        $totalPaid = round((float) $payments->sum('amount'), 2);
        $balance = round($totalCharges - $totalPaid, 2);
        $note = (string) ($services->filter(fn ($s) => trim((string) $s->note) !== '')->last()->note ?? '');

        /* ---------- old SOA.php / CSOA.php arrays → your ODT templates (resources/templates) ---------- */
        $f2 = fn ($v) => number_format((float) $v, 2);
        // Less column = Less + withholding + discount, VAT column = VAT (Option) -> each row adds up:
        // unit price x qty + surcharge + VAT - less = amount (same Total as the Billing Dashboard)
        $lessOf = fn ($s) => (float) $s->less + (float) $s->cal_wh + (float) $s->cal_disc;
        $vatOf = fn ($s) => (float) $s->cal_vat;

        $data2 = $payments->map(function ($p) use ($f2) {
            $ref = strlen((string) ($p->ar_number ?? '')) > 2 ? $p->ar_number
                : (strlen((string) ($p->ap_number ?? '')) > 2 ? $p->ap_number : (strlen((string) ($p->or_number ?? '')) > 2 ? $p->or_number : ''));
            return [
                'data1' => (string) $p->service,
                'data2' => $p->payment_date ? substr((string) $p->payment_date, 0, 10) : '',
                'data3' => (string) ($p->service_period ?? ''),
                'data4' => (string) ($p->payment_type ?? ''),
                'data5' => (string) ($p->receipt_type ?? ''),
                'data6' => (string) $ref,
                'data7' => $f2($p->amount),
                'data8' => (string) ($p->branch_code ?? ''),
            ];
        })->values()->all();

        $vars = [
            'Title' => $title, 'TaxPayer' => $taxPayer, 'Tradename' => $tradeName,
            'TIN' => $this->billingTin($account, $client), 'Address' => $this->billingAddress($account, $client),
            'SOANum' => $soaNo, 'BillingPeriod' => $billingPeriod, 'Note' => $note,
            'TP' => $f2($totalPaid), 'TS' => $f2($totalCharges), 'TC' => $f2($services->sum('service_fee')),
            'LWT' => $f2($services->sum($lessOf)), 'VAT' => $f2($services->sum($vatOf)), 'NAD' => $f2($totalCharges), 'PR' => $f2($totalPaid),
            'OB' => $f2($balance), 'BT' => $f2($balance), 'TB' => $f2($balance),
            'TB_Text' => $this->billingWords($balance) . ' (' . $f2($balance) . ')',
            'No' => $printNo ?? 1,
        ];

        $tbs = $this->billingTbs();
        $tbs->VarRef = [];                                            // [onshow.*] fields read from here (old: global variables)
        foreach ($vars as $k => $v) $tbs->VarRef[$k] = $v;

        if ($type === 'C_SOA') {
            // old CSOA.php → SOA_v2_fixed_FINAL: [mb.data0] trade name, [mb.data1] subtotal, [sb.data1..8] its services
            $SOA_Data = [];
            foreach ($services->groupBy(fn ($s) => trim(($s->trade_name ?? '') . ' - ' . ($s->branch_type ?? '') . ' ' . ($s->branch_code ?? ''))) as $trade => $rows) {
                $SOA_Data[] = [
                    'data0' => $trade,
                    'data1' => $f2($rows->sum('net')),
                    'matches' => $rows->map(fn ($s) => [
                        'data1' => (string) $s->service_period, 'data2' => (string) $s->service,
                        'data3' => $f2($s->qty), 'data4' => $f2($s->service_fee), 'data5' => $f2($s->surcharge),
                        'data6' => $f2($vatOf($s)), 'data7' => $f2($lessOf($s)), 'data8' => $f2($s->net),
                    ])->values()->all(),
                ];
            }
            $tbs->VarRef['SOA_Data'] = $SOA_Data;
            $tbs->LoadTemplate($this->billingTemplate('SOA_v2_fixed_FINAL'), OPENTBS_ALREADY_UTF8);
            $tbs->MergeBlock('mb', 'array', 'SOA_Data');
            $tbs->MergeBlock('sb', 'array', 'SOA_Data[%p1%][matches]');
        } else {
            // old SOA.php → SOA_v2_fixed (SOA2: SOA_v2_fixed2): [a.data1..8] services
            $data = $services->map(fn ($s) => [
                'data1' => (string) $s->service_period, 'data2' => (string) $s->service,
                'data3' => (string) (0 + (float) $s->qty), 'data4' => $f2($s->service_fee), 'data5' => $f2($s->surcharge),
                'data6' => $f2($vatOf($s)), 'data7' => $f2($lessOf($s)), 'data8' => $f2($s->net),
            ])->values()->all();
            $tbs->LoadTemplate($this->billingTemplate($type === 'SOA2' ? 'SOA_v2_fixed2' : 'SOA_v2_fixed'), OPENTBS_ALREADY_UTF8);
            $tbs->MergeBlock('a', $data);
        }

        // payments: the 'pay' part is removed when there are none (old code)
        $tbs->MergeBlock('pay', $data2 ? [['show' => 1]] : []);
        $tbs->MergeBlock('b', $data2);

        $odt = $this->tempFile('odt');
        $tbs->Show(OPENTBS_FILE, $odt);
        $pdf = $this->officeToPdf($odt);
        @unlink($odt);

        $name = preg_replace('/[\\\\\/:*?"<>|]+/', '-', trim("{$taxPayer} - {$t->trans_number}")) . '.pdf';
        return response()->download($pdf, $name, ['Content-Type' => 'application/pdf'], 'inline')->deleteFileAfterSend(true);
    }

    /** TinyButStrong + OpenTBS (composer require tinybutstrong/opentbs), or the old tbs_class.php / tbs_plugin_opentbs.php files */
    private function billingTbs(): \clsTinyButStrong
    {
        if (!class_exists('clsTinyButStrong') || !class_exists('clsOpenTBS')) {
            foreach ([app_path('Libraries/tbs'), app_path('Libraries'), base_path('libraries/tbs'), resource_path('templates')] as $dir) {
                if (!class_exists('clsTinyButStrong') && is_file("{$dir}/tbs_class.php")) require_once "{$dir}/tbs_class.php";
                if (!class_exists('clsOpenTBS') && is_file("{$dir}/tbs_plugin_opentbs.php")) require_once "{$dir}/tbs_plugin_opentbs.php";
            }
        }
        abort_unless(class_exists('clsTinyButStrong') && class_exists('clsOpenTBS'), 422,
            'OpenTBS is missing. Run: composer require tinybutstrong/opentbs  (or copy tbs_class.php and tbs_plugin_opentbs.php to app/Libraries/tbs).');
        $tbs = new \clsTinyButStrong();
        $tbs->Plugin(TBS_INSTALL, OPENTBS_PLUGIN);
        $tbs->NoErr = true;                                           // a field missing in the template is not an error
        return $tbs;
    }

    /** resources/templates/{name}.odt */
    private function billingTemplate(string $name): string
    {
        foreach ([resource_path("templates/{$name}.odt"), resource_path("templates/{$name}"), resource_path("report-templates/{$name}.odt")] as $f) {
            if (is_file($f)) return $f;
        }
        abort(422, "Template {$name}.odt not found in " . resource_path('templates'));
    }

    /** any office file (ODT) → PDF with LibreOffice (same search / lock / profile as toPdf) */
    private function officeToPdf(string $file): string
    {
        @set_time_limit(300);
        $outDir = dirname($file);
        $pdf = $outDir . DIRECTORY_SEPARATOR . pathinfo($file, PATHINFO_FILENAME) . '.pdf';
        $win = PHP_OS_FAMILY === 'Windows';
        $candidates = array_filter([
            config('services.libreoffice.path'),
            env('LIBREOFFICE_PATH'),
            ...($win ? [
                'C:\\Program Files\\LibreOffice\\program\\soffice.com',
                'C:\\Program Files\\LibreOffice\\program\\soffice.exe',
                'C:\\Program Files (x86)\\LibreOffice\\program\\soffice.com',
                'C:\\Program Files (x86)\\LibreOffice\\program\\soffice.exe',
            ] : ['/usr/bin/soffice', '/usr/bin/libreoffice', '/usr/local/bin/soffice', '/opt/libreoffice/program/soffice']),
        ]);
        $profileUrl = 'file:///' . ltrim(str_replace('\\', '/', storage_path('app/libreoffice-profile')), '/');
        $lock = fopen(storage_path('app/libreoffice.lock'), 'c');
        $tried = [];
        foreach (array_unique($candidates) as $soffice) {
            if (!is_file($soffice)) { $tried[] = "{$soffice}: not found"; continue; }
            if ($win && str_ends_with(strtolower($soffice), '.exe') && is_file(substr($soffice, 0, -4) . '.com')) $soffice = substr($soffice, 0, -4) . '.com';
            if ($lock) flock($lock, LOCK_EX);
            [$code, $out] = $this->run([$soffice, "-env:UserInstallation={$profileUrl}", '--headless', '--norestore', '--nologo',
                '--convert-to', 'pdf', '--outdir', $outDir, $file], 180);
            for ($i = 0; $i < 40 && !is_file($pdf); $i++) usleep(250000);
            if ($lock) flock($lock, LOCK_UN);
            if (is_file($pdf) && filesize($pdf) > 0) { if ($lock) fclose($lock); return $pdf; }
            $tried[] = "{$soffice}: exit {$code} " . trim(mb_substr($out, 0, 300));
        }
        if ($lock) fclose($lock);
        logger()->warning('SOA PDF failed', ['tried' => $tried]);
        abort(response()->json([
            'message' => "Couldn't make the PDF. Install LibreOffice or set LIBREOFFICE_PATH in .env to your soffice.exe.",
            'tried' => $tried,
        ], 422));
    }

    private function billingCol(string $table, array $names): ?string
    {
        static $cache = [];
        $cols = $cache[$table] ??= \Illuminate\Support\Facades\Schema::hasTable($table) ? \Illuminate\Support\Facades\Schema::getColumnListing($table) : [];
        foreach ($names as $n) foreach ($cols as $c) if (strcasecmp($c, $n) === 0) return $c;
        return null;
    }

    /** old: CONCAT(LastName,' ',FirstName,' ',MiddleName) — or the registered / business name */
    private function billingClientName($client): string
    {
        if (!$client) return '';
        $person = trim(implode(' ', array_filter([$client->last_name ?? '', $client->first_name ?? '', $client->middle_name ?? ''])));
        foreach (['registered_name', 'client_name', 'business_name', 'company_name', 'name'] as $c) {
            if (!empty($client->$c) && trim((string) $client->$c) !== '') return $person !== '' ? $person : trim((string) $client->$c);
        }
        return $person;
    }

    /** old: CONCAT(Street,' ',Barangay,' ',CityMun,' ',Province) */
    private function billingAddress($account, $client): string
    {
        $DB = \Illuminate\Support\Facades\DB::class;
        $src = fn ($k) => !empty($account->$k) ? $account->$k : ($client->$k ?? null);
        $place = function (array $tables, $id, array $keys) use ($DB) {
            if (!$id) return '';
            foreach ($tables as $t) {
                if (!\Illuminate\Support\Facades\Schema::hasTable($t)) continue;
                $row = (array) ($DB::table($t)->where('id', $id)->first() ?? []);
                foreach ($keys as $k) if (isset($row[$k]) && trim((string) $row[$k]) !== '') return trim((string) $row[$k]);
                return '';
            }
            return '';
        };
        return trim(preg_replace('/\s+/', ' ', implode(' ', [
            (string) ($src('street') ?? ''),
            $place(['m_barangay', 'm_brgy', 'm_barangays'], $src('brgy_id'), ['barangay', 'brgy', 'name', 'description']),
            $place(['m_city_mun', 'm_city', 'm_city_municipality', 'm_cities'], $src('city_id'), ['city_mun', 'citymun', 'city', 'name', 'description']),
            $place(['m_province', 'm_provinces'], $src('province_id'), ['province', 'name', 'description']),
        ])));
    }

    /** old: tbl_client_valid_id.IDNum where Institution = 'BIR' (new: ClientValidId::bir()) */
    private function billingTin($account, $client): string
    {
        $DB = \Illuminate\Support\Facades\DB::class;
        $clientNum = $account->client_num ?? $client->client_num ?? null;
        if ($clientNum && class_exists(\App\Models\ClientValidId::class)) {
            $tin = (string) \App\Models\ClientValidId::bir()->where('client_num', $clientNum)->orderByDesc('id')->value('id_num');
            if (trim($tin) !== '') return trim($tin);
        }
        if ($clientNum) {
            foreach (['m_client_valid_id', 'm_client_valid_ids'] as $t) {
                if (!\Illuminate\Support\Facades\Schema::hasTable($t)) continue;
                $inst = $this->billingCol($t, ['institution', 'institution_name']);
                $num = $this->billingCol($t, ['id_num', 'idnum', 'id_number']);
                if (!$num) break;
                $tin = (string) $DB::table($t)->where('client_num', $clientNum)
                    ->when($inst, fn ($q) => $q->where($inst, 'BIR'))->orderByDesc('id')->value($num);
                if (trim($tin) !== '') return trim($tin);
            }
        }
        return (string) ($account->tin ?? $client->tin ?? '');
    }

    /** old getOrIncrementSOAPrintCount (tbl2_generated_soa_no) — counts only if the table is there */
    private function billingPrintCount(string $ref): ?int
    {
        $DB = \Illuminate\Support\Facades\DB::class;
        foreach (['t_generated_soa_no', 'm_generated_soa_no', 'tbl2_generated_soa_no'] as $table) {
            if (!\Illuminate\Support\Facades\Schema::hasTable($table)) continue;
            $refCol = $this->billingCol($table, ['reference_no', 'referenceno']);
            $genCol = $this->billingCol($table, ['generated_no', 'generatedno']);
            $noCol = $this->billingCol($table, ['no_of_print', 'noofprint']);
            if (!$refCol || !$noCol) return null;
            $row = $DB::table($table)->where($refCol, $ref)->first();
            $upd = $this->billingCol($table, ['updated_at', 'date_updated', 'dateupdated']);
            $add = $this->billingCol($table, ['created_at', 'date_added', 'dateadded']);
            if ($row) {
                $n = (int) $row->$noCol + 1;
                $DB::table($table)->where($refCol, $ref)->update(array_filter([$noCol => $n, $upd => $upd ? now() : null], fn ($v, $k) => $k !== '', ARRAY_FILTER_USE_BOTH));
                return $n;
            }
            $DB::table($table)->insert(array_filter([$refCol => $ref, $genCol => $ref, $noCol => 1, $add => now(), $upd => now()], fn ($v, $k) => $k !== '', ARRAY_FILTER_USE_BOTH));
            return 1;
        }
        return null;
    }

    /** old convertIntegerToWords: whole pesos */
    private function billingWords(float $amount): string
    {
        $n = (int) round(abs($amount));
        if ($n === 0) return 'ZERO PESOS';
        $ones = ['ZERO', 'ONE', 'TWO', 'THREE', 'FOUR', 'FIVE', 'SIX', 'SEVEN', 'EIGHT', 'NINE', 'TEN', 'ELEVEN', 'TWELVE',
            'THIRTEEN', 'FOURTEEN', 'FIFTEEN', 'SIXTEEN', 'SEVENTEEN', 'EIGHTEEN', 'NINETEEN'];
        $tens = ['', '', 'TWENTY', 'THIRTY', 'FORTY', 'FIFTY', 'SIXTY', 'SEVENTY', 'EIGHTY', 'NINETY'];
        $scales = ['', ' THOUSAND', ' MILLION', ' BILLION'];
        $hundreds = function (int $x) use ($ones, $tens) {
            $s = '';
            if ($x >= 100) { $s .= $ones[intdiv($x, 100)] . ' HUNDRED'; $x %= 100; if ($x) $s .= ' '; }
            if ($x >= 20) { $s .= $tens[intdiv($x, 10)]; $x %= 10; if ($x) $s .= ' ' . $ones[$x]; }
            elseif ($x > 0) $s .= $ones[$x];
            return $s;
        };
        $s = '';
        for ($i = 0; $n > 0; $i++, $n = intdiv($n, 1000)) {
            if ($n % 1000) $s = trim($hundreds($n % 1000) . $scales[$i] . ' ' . $s);
        }
        return ($amount < 0 ? 'NEGATIVE ' : '') . $s . ' PESOS';
    }
    public function returnArPrint(Request $request, string $transNumber)
    {
        try {
            $DB = \Illuminate\Support\Facades\DB::class;
            $t = $DB::table('t_transaction')->where('trans_number', $transNumber)->first();
            abort_if(!$t, 404, 'Please select transaction');
            $ids = array_values(array_filter(array_map('intval', explode(',', (string) $request->query('ids', '')))));
            abort_if(!$ids, 422, 'Please select service');

            $account = $DB::table('m_client_account')->where('id', $t->ca_id)->first();
            $client = $account ? $DB::table('m_client')->where('client_num', $account->client_num)->first() : null;

            $svcCol = $this->billingCol('t_service', ['service']) ? 'S.service' : "''";
            $rows = $DB::table('t_service as S')
                ->leftJoin('m_service_list as L', 'L.id', '=', 'S.ser_list_id')
                ->where('S.trans_number', $transNumber)
                ->whereIn('S.id', $ids)
                ->orderBy('S.id')
                ->get(['S.id', 'S.total_service_fee', 'S.prep_target_date',
                    $DB::raw("COALESCE(NULLIF({$svcCol}, ''), L.name, '') AS service")]);
            abort_if($rows->isEmpty(), 422, 'Please select service');

            // old: data1 = selected service period, data2 = service, data3 = TOTAL, data4 = due date
            $data = [];
            $fTotal = 0.0;
            foreach ($rows as $r) {
                $amt = (float) ($r->total_service_fee ?? 0);
                $data[] = [
                    'data1' => (string) $t->service_period,
                    'data2' => (string) $r->service,
                    'data3' => number_format($amt, 2),
                    'data4' => $r->prep_target_date ? substr((string) $r->prep_target_date, 0, 10) : '',
                ];
                $fTotal += $amt;
            }

            $tin = $this->billingTin($account, $client);
            $clientName = $this->billingClientName($client);

            $tbs = $this->billingTbs();
            // old merge.php globals used by [onshow.*] in PrintAR.odt
            $tbs->VarRef['TIN'] = $tin;
            $tbs->VarRef['ClientName'] = $clientName;
            $tbs->VarRef['ARNumber'] = (string) $t->trans_number;
            $tbs->VarRef['Total'] = number_format($fTotal, 2);
            $tbs->VarRef['FTotal'] = $fTotal;
            $tbs->LoadTemplate($this->billingTemplate('PrintAR'), OPENTBS_ALREADY_UTF8);
            $tbs->MergeBlock('b', $data);

            $odt = $this->tempFile('odt');
            $tbs->Show(OPENTBS_FILE, $odt);
            $pdf = $this->officeToPdf($odt);
            @unlink($odt);

            $name = preg_replace('/[\\\\\/:*?"<>|]+/', '-', trim("{$tin} - {$clientName}")) . '.pdf';
            return response()->download($pdf, $name, ['Content-Type' => 'application/pdf'], 'inline')->deleteFileAfterSend(true);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface | \Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            return response()->json([
                'message' => 'Print AR failed: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')',
            ], 422);
        }
    }
    /* ======================= Billing → Deposit: PRINT R1 (old merge.php → PrintR1.odt, view qry2_deposit_r1) ======================= */
    // GET /billing/deposit/r1?date=YYYY-MM-DD   deposited payments of that DEPOSIT date (the date saved by the Deposit button)
    /* ======================= Billing → Deposit: PRINT R1 (old merge.php → PrintR1.odt, view qry2_deposit_r1) ======================= */
    // GET /billing/deposit/r1?date=YYYY-MM-DD   deposited payments of that DEPOSIT date (the date saved by the Deposit button)
    public function depositR1Print(Request $request)
    {
        try {
            $DB = \Illuminate\Support\Facades\DB::class;
            $date = $request->validate(['date' => ['nullable', 'date']])['date'] ?? now()->toDateString();

            $p = fn (array $n) => $this->billingCol('t_payment', $n);
            $slip = $p(['dep_slip_number']);
            $payDate = $p(['payment_date']);
            $depDate = $p(['prepared_date']) ?: $payDate;                     // Deposit → prepared_date = deposit date
            abort_if(!$slip || !$depDate, 422, 't_payment has no dep_slip_number / prepared_date column.');

            $trade = $this->billingCol('m_client_account', ['trade_name', 'business_name', 'name']);
            $q = $DB::table('t_payment as P')
                ->leftJoin('m_client_account as A', 'A.id', '=', 'P.ca_id')
                ->leftJoin('m_client as C', 'C.client_num', '=', 'A.client_num')
                ->whereNotNull("P.{$slip}")->where("P.{$slip}", '<>', '')          // old: DepSlipNumber IS NOT NULL
                ->whereDate("P.{$depDate}", $date)
                ->select(['P.*', 'A.branch_code', 'A.client_num as acc_client_num',
                    $DB::raw($trade ? "A.{$trade} AS trade_name" : "'' AS trade_name"),
                    $DB::raw(($this->billingCol('m_client', ['last_name']) ? 'C.last_name' : "''") . ' AS client_last_name')]);

            // lookups (old LEFT JOINs) – only if the tables exist
            $lookup = function (string $table, string $fk, string $as, array $cols) use ($q, $DB) {
                if (!\Illuminate\Support\Facades\Schema::hasTable($table) || !$this->billingCol('t_payment', [$fk])) return;
                $q->leftJoin("{$table} as {$as}", "{$as}.id", '=', "P.{$fk}");
                foreach ($cols as $alias => $names) {
                    $c = $this->billingCol($table, $names);
                    $q->addSelect($DB::raw(($c ? "{$as}.{$c}" : "''") . " AS {$alias}"));
                }
            };
            $lookup('m_payment_col_type', 'payment_col_type_id', 'COL', ['col_type_name' => ['name', 'payment_col_type']]);
            $lookup('m_payment_type', 'payment_type_id', 'PT', ['payment_type_name' => ['name', 'payment_type']]);
            $lookup('m_payment_receipt_type', 'receipt_type_id', 'RT', ['receipt_type_name' => ['name', 'receipt_type'], 'receipt_type_desc' => ['description', 'name']]);

            // old: NOT EXISTS (tbl_service.ReturnStatusID IN (3,4))
            if (($ret = $this->billingCol('t_service', ['return_status_id'])) && $p(['service_id'])) {
                $q->whereNotExists(fn ($w) => $w->from('t_service as Z')->whereColumn('Z.id', 'P.service_id')->whereIn("Z.{$ret}", [3, 4]));
            }

            $rows = $q->orderBy('P.id')->get();
            // like the old merge.php: no rows → still print the R1 (empty list)

            // same as the old PrintR1.php: grouped by collection type → header row, lines (numbered), TOTAL:, then GRAND TOTAL:
            $day = fn ($v) => $v ? substr((string) $v, 0, 10) : '';
            $blank = ['payment_id' => '', 'client_name' => '', 'payment_date' => '', 'period' => '', 'amount' => '',
                'tender' => '', 'details' => '', 'or_num' => '', 'ar_num' => '', 'remarks' => ''];
            $groups = [];
            $n = 1;
            foreach ($rows as $r) {
                $amount = (float) ($r->amount ?? 0);
                $co = (float) ($r->co_amount ?? 0);
                $net = (float) ($r->total_amount ?? 0) ?: $amount - $co;
                $label = trim((string) ($r->col_type_name ?? '')) ?: 'OTHERS';
                $groups[$label] ??= ['rows' => [], 'subtotal' => 0.0];
                $groups[$label]['subtotal'] += $net;
                // fields used by DepositR1_FINAL.odt:  [r.payment_id;block=tbs:row] [r.client_name] [r.payment_date] ...
                $groups[$label]['rows'][] = [
                    'payment_id' => $n++,
                    'client_name' => trim((string) ($r->trade_name ?? '')) !== '' ? $r->trade_name : ($r->client_last_name ?? ''),
                    'payment_date' => $day($payDate ? ($r->{$payDate} ?? null) : null),
                    'period' => $r->service_period ?? '',
                    'amount' => number_format($net, 2),
                    'tender' => $r->payment_type_name ?? '',
                    'details' => trim(($r->details1 ?? '') . ' ' . ($r->details2 ?? '')),
                    'or_num' => $r->or_number ?? '',
                    'ar_num' => $r->ar_number ?? '',
                    'remarks' => $r->remarks ?? '',
                ];
            }
            $total = 0.0;
            $data = [];
            foreach ($groups as $label => $g) {
                $data[] = ['payment_id' => $label] + $blank;                                               // group header
                array_push($data, ...$g['rows']);                                                          // lines
                $data[] = ['period' => 'TOTAL:', 'amount' => number_format($g['subtotal'], 2)] + $blank;    // subtotal
                $total += $g['subtotal'];
            }
            $data[] = ['period' => 'GRAND TOTAL:', 'amount' => number_format($total, 2)] + $blank;         // footer

            $tbs = $this->billingTbs();
            // [onshow.DepSlipNumber]: the deposit slip no(s). of that date
            $tbs->VarRef['DepSlipNumber'] = $rows->pluck($slip)->filter()->unique()->implode(', ');
            $tbs->VarRef['DepositDate'] = $date;
            $tbs->VarRef['Total'] = number_format($total, 2);
            $tbs->LoadTemplate($this->billingTemplate('DepositR1_FINAL'), OPENTBS_ALREADY_UTF8);
            $tbs->MergeBlock('r', $data);

            $odt = $this->tempFile('odt');
            $tbs->Show(OPENTBS_FILE, $odt);
            $pdf = $this->officeToPdf($odt);
            @unlink($odt);

            return response()->download($pdf, "R1-{$date}.pdf", ['Content-Type' => 'application/pdf'], 'inline')->deleteFileAfterSend(true);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface | \Illuminate\Http\Exceptions\HttpResponseException | \Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            return response()->json([
                'message' => 'Print R1 failed: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')',
            ], 422);
        }
    }
    /* ======================= Monitoring → Collection Monitoring: Excel ======================= */

    /* POST /api/print/collection-monitoring — all rows of the current filters (from ?export=1) → { token } */
    public function collectionExcelPrepare(Request $request)
    {
        $d = $request->validate([
            'from'   => ['required', 'date'],
            'to'     => ['required', 'date'],
            'type'   => ['nullable', 'string', 'max:20'],
            'head'   => ['required', 'array', 'max:30'],
            'rows'   => ['present', 'array', 'max:100000'],
            'rows.*' => ['array', 'max:30'],
            'total'  => ['nullable', 'array', 'max:30'],
        ]);
        $clean = fn ($r) => array_map(fn ($v) => is_int($v) || is_float($v) ? (float) $v : mb_substr((string) ($v ?? ''), 0, 500), array_values($r));

        $token = Str::random(32);
        Cache::put($this->collectionExcelKey($request, $token), [
            'from'  => $d['from'],
            'to'    => $d['to'],
            'type'  => $d['type'] ?? 'All',
            'head'  => array_map('strval', $d['head']),
            'rows'  => array_map($clean, $d['rows']),
            'total' => $clean($d['total'] ?? []),
        ], now()->addMinutes(10));

        return response()->json(['token' => $token]);
    }

    /* GET /api/print/collection-monitoring/{token} → CollectionMonitoring-{Username}.xlsx */
    public function collectionExcel(Request $request, string $token)
    {
        $s = Cache::pull($this->collectionExcelKey($request, $token));
        abort_if(!$s, 404, 'This export has expired. Press Excel again.');
        $who = $request->user()?->username ?? 'report';

        // old Print: CollectionMonitoring.xlsx, [b.data1] … [b.data13] (# … Deposited; no Status), totals line at the end
        $template = method_exists($this, 'template') ? $this->template('CollectionMonitoring.xlsx') : '';
        if (is_file($template) && method_exists($this, 'fillTemplate')) {
            $h = [];
            if (method_exists($this, 'journalScope') && method_exists($this, 'companyHeader')) {
                [, $account] = $this->journalScope($request, 'current');
                $h = $this->companyHeader($account) ?? [];
            }
            $data = array_map(fn ($r) => array_slice($r, 0, 13), $s['rows']);
            if ($s['total']) $data[] = array_slice($s['total'], 0, 13);
            $ss = $this->fillTemplate($template, ['m' => [
                'TradeName' => (string) ($h['trade_name'] ?? ''), 'TIN' => (string) ($h['tin'] ?? ''),
                'Street' => (string) ($h['address'] ?? ''), 'RDateRange' => "{$s['from']} - {$s['to']}",
            ]], $data);
            $xlsx = method_exists($this, 'tempFile') ? $this->tempFile('xlsx') : tempnam(sys_get_temp_dir(), 'col') . '.xlsx';
            (new Xlsx($ss))->save($xlsx);
            $ss->disconnectWorksheets();
            return response()->download($xlsx, "CollectionMonitoring-{$who}.xlsx", [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(true);
        }

        // no template: full sheet (all columns incl. Status)
        $ss = new Spreadsheet();
        $sh = $ss->getActiveSheet();
        $sh->setTitle('Collection Monitoring');
        $n = max(1, count($s['head']));
        $last = Coordinate::stringFromColumnIndex($n);
        $amountCol = array_search('Amount received', $s['head'], true);

        $sh->setCellValue('A1', 'Collection Monitoring');
        $sh->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sh->setCellValueExplicit('A2', "PF · Return · EO payments  ·  Type: {$s['type']}  ·  {$s['from']} to {$s['to']}", DataType::TYPE_STRING);

        $hr = 4;
        foreach ($s['head'] as $c => $t) $sh->setCellValueExplicit(Coordinate::stringFromColumnIndex($c + 1) . $hr, $t, DataType::TYPE_STRING);
        $sh->getStyle("A{$hr}:{$last}{$hr}")->applyFromArray([
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D4ED8']],
            'alignment' => ['vertical' => 'center'],
        ]);

        $r = $hr + 1;
        $put = function (array $line, int $r) use ($sh) {
            foreach ($line as $c => $val) {
                $cell = Coordinate::stringFromColumnIndex($c + 1) . $r;
                if (is_float($val) || is_int($val)) $sh->setCellValue($cell, $val);
                elseif ($val !== '') $sh->setCellValueExplicit($cell, (string) $val, DataType::TYPE_STRING);
            }
        };
        foreach ($s['rows'] as $line) $put($line, $r++);
        $lastData = $r - 1;
        if ($s['total']) {
            $put($s['total'], $r);
            $sh->getStyle("A{$r}:{$last}{$r}")->applyFromArray([
                'font'    => ['bold' => true],
                'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF2FF']],
                'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN], 'bottom' => ['borderStyle' => Border::BORDER_DOUBLE]],
            ]);
            $r++;
        }
        $end = max($hr, $r - 1);

        if ($amountCol !== false) {
            $col = Coordinate::stringFromColumnIndex($amountCol + 1);
            $sh->getStyle("{$col}" . ($hr + 1) . ":{$col}{$end}")->getNumberFormat()->setFormatCode('#,##0.00;(#,##0.00)');
            $sh->getStyle("{$col}{$hr}:{$col}{$end}")->getAlignment()->setHorizontal('right');
        }
        $sh->getStyle("A{$hr}:{$last}{$end}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
        for ($c = 1; $c <= $n; $c++) $sh->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setAutoSize(true);
        $sh->freezePane('A' . ($hr + 1));
        $sh->setAutoFilter("A{$hr}:{$last}" . max($hr, $lastData));

        $name = "CollectionMonitoring-{$who}.xlsx";
        $xlsx = method_exists($this, 'tempFile') ? $this->tempFile('xlsx') : tempnam(sys_get_temp_dir(), 'col') . '.xlsx';
        (new Xlsx($ss))->save($xlsx);
        $ss->disconnectWorksheets();

        return response()->download($xlsx, $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    private function collectionExcelKey(Request $request, string $token): string
    {
        $u = $request->user();
        return 'print:col:' . ($u ? class_basename($u) . ':' . $u->getKey() : 'guest') . ':' . preg_replace('/\W/', '', $token);
    }

    /* GET /api/print/purchase-order/{poNumber}   → PURCHASE-ORDER-{po}.pdf (inline) */
    public function poPrint(Request $request, string $poNumber)
    {
        try {
            [$pdf, $po] = $this->poMakePdf($request, $poNumber);
            return response()->download($pdf, "PURCHASE-ORDER-{$po->po_number}.pdf", ['Content-Type' => 'application/pdf'], 'inline')
                ->deleteFileAfterSend(true);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface | \Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'PO print failed: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'], 422);
        }
    }
     public function poShareLink(Request $request, string $poNumber)
    {
        try {
            [$pdf, $po] = $this->poMakePdf($request, $poNumber);
            $key = 'Shared_PO/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $po->po_number) . '-' . bin2hex(random_bytes(8)) . '.pdf';
            $disk = \Illuminate\Support\Facades\Storage::disk('s3');
            $disk->put($key, file_get_contents($pdf), ['ContentType' => 'application/pdf', 'ContentDisposition' => 'inline; filename="PURCHASE-ORDER-' . $po->po_number . '.pdf"']);
            @unlink($pdf);
            return response()->json(['url' => $disk->temporaryUrl($key, now()->addDays(7)), 'expires' => now()->addDays(7)->toDateString()]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface | \Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'Could not make the link: ' . $e->getMessage()], 422);
        }
    }
 
    /* POST /api/print/purchase-order/{poNumber}/email   { to: ["a@x.com", "b@y.com"], subject, message } → PDF attached, to all of them */
    public function poEmail(Request $request, string $poNumber)
    {
        $d = $request->validate([
            'to'      => ['required', 'array', 'min:1', 'max:20'],
            'to.*'    => ['required', 'email'],
            'subject' => ['nullable', 'string', 'max:200'],
            'message' => ['nullable', 'string', 'max:5000'],
        ], ['to.required' => 'Add at least one email address.', 'to.*.email' => 'One of the email addresses is not valid.']);
        try {
            [$pdf, $po] = $this->poMakePdf($request, $poNumber);
            $name = "PURCHASE-ORDER-{$po->po_number}.pdf";
            $subject = trim((string) ($d['subject'] ?? '')) ?: 'Purchase Order ' . (($po->document_no ?? '') ?: $po->po_number);
            \Illuminate\Support\Facades\Mail::raw((string) ($d['message'] ?? '') ?: 'Please see the attached purchase order.', function ($m) use ($d, $subject, $pdf, $name) {
                $m->to(array_values(array_unique($d['to'])))->subject($subject)->attach($pdf, ['as' => $name, 'mime' => 'application/pdf']);
            });
            @unlink($pdf);
            return response()->json(['message' => 'Sent to ' . count(array_unique($d['to'])) . ' email address(es).']);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface | \Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'Email not sent: ' . $e->getMessage()], 422);
        }
    }
 
    /** builds the Purchase Order PDF → [pdf path, po row] */
    private function poMakePdf(Request $request, string $poNumber): array
    {
            $by = $this->addedByFor($request);
            $po = \Illuminate\Support\Facades\DB::table('t_porder_master')->where('added_by', $by)->where('po_number', $poNumber)->first();
            abort_if(!$po, 404, 'Purchase order not found.');
 
            $DB = \Illuminate\Support\Facades\DB::class;
            $lines = $DB::table('t_porder_detail as L')
                ->leftJoin('m_items as I', 'I.id', '=', 'L.item_id')
                ->leftJoin('m_unit_type as U', 'U.id', '=', 'L.unit_type_id')
                ->where('L.po_number', $po->po_number)->orderBy('L.id')
                ->get(['L.qty', 'L.price', 'L.discount_amount', 'L.net_of_vat', 'L.vat_exempt', 'L.non_vat', 'L.zero_rated',
                    $DB::raw("COALESCE(NULLIF(I.description, ''), I.item_code, '') AS description"), $DB::raw("COALESCE(U.name, '') AS unit")]);
 
            // company header = business account of the user
            $caid = $this->caidFor($request);
            $a = $caid ? $DB::table('m_client_account')->where('id', $caid)->first() : null;
            $address = $a ? strtoupper(collect([
                $a->street ?? null,
                $this->poPlace('m_barangay', $a->brgy_id ?? null, ['barangay', 'name', 'description']),
                $this->poPlace('m_city_mun', $a->city_id ?? null, ['city_mun', 'citymun', 'name', 'description']),
                $this->poPlace('m_province', $a->province_id ?? null, ['province', 'name', 'description']),
            ])->map(fn ($x) => trim((string) $x))->filter()->implode(' ')) : '';
            $contact = $a ? collect([$a->phone_num ?? null, $a->tell_num ?? null])->map(fn ($x) => trim((string) $x))->filter()->implode(' / ') : '';
 
            // withholding: 1% / 2% … from the ATC used
            $rates = \App\Models\ATC::whereIn('id', array_filter([(int) ($po->atc_it_id ?? 0), (int) ($po->atc_vt_id ?? 0)]))->pluck('rate')
                ->map(fn ($r) => ((float) $r > 1 ? (float) $r : (float) $r * 100))->filter()->map(fn ($r) => rtrim(rtrim(number_format($r, 2), '0'), '.') . '%')->implode(' + ');
 
            $u = $request->user();
            $prepared = trim((string) ($u->name ?? '')) ?: trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: (string) ($u->username ?? '');
 
            $ss = $this->poSheet([
                'company'   => (string) ($a->trade_name ?? ''),
                'logo'      => $this->poLogo($a),     // temp file of the account's logo (S3 Company_logo/), or null
                'address'   => $address,
                'contact'   => $contact,
                'no'        => (string) (($po->document_no ?? '') ?: $po->po_number),
                'supplier'  => strtoupper((string) $DB::table('m_vendor_customer')->where('id', $po->vendor_id)->value('name')),
                'date'      => $po->po_date ? \Carbon\Carbon::parse($po->po_date)->format('F j, Y') : '',
                'remarks'   => (string) ($po->remarks ?? ''),
                'rate'      => $rates,
                'withhold'  => round((float) ($po->{'2307_it'} ?? 0) + (float) ($po->{'2307_vt'} ?? 0), 2),
                'net'       => round((float) $po->grand_total, 2),
                'netOfVat'  => round($lines->sum(fn ($l) => (float) $l->net_of_vat + (float) $l->vat_exempt + (float) $l->non_vat + (float) $l->zero_rated), 2),
                'prepared'  => strtoupper($prepared),
                'lines'     => $lines->map(fn ($l) => [
                    'qty' => (float) $l->qty, 'unit' => (string) $l->unit, 'description' => strtoupper((string) $l->description),
                    'price' => (float) $l->price, 'amount' => round((float) $l->qty * (float) $l->price - (float) $l->discount_amount, 2),
                ])->all(),
            ]);
 
            $pdf = $this->poToPdf($ss);
            if ($this->poLogoTmp) @unlink($this->poLogoTmp);
            return [$pdf, $po];
    }
    /** xlsx → PDF with LibreOffice, AS IS (no pdfLayout: the form keeps its own fonts, widths and margins) */
    private function poToPdf(Spreadsheet $ss): string
    {
        @set_time_limit(300);
        $xlsx = $this->tempFile('xlsx');
        (new Xlsx($ss))->save($xlsx);
        $ss->disconnectWorksheets();
        $outDir = dirname($xlsx);
        $pdf = $outDir . DIRECTORY_SEPARATOR . pathinfo($xlsx, PATHINFO_FILENAME) . '.pdf';
 
        $win = PHP_OS_FAMILY === 'Windows';
        $candidates = array_filter([
            config('services.libreoffice.path'),
            env('LIBREOFFICE_PATH'),
            ...($win ? ['C:\\Program Files\\LibreOffice\\program\\soffice.com', 'C:\\Program Files\\LibreOffice\\program\\soffice.exe',
                        'C:\\Program Files (x86)\\LibreOffice\\program\\soffice.com', 'C:\\Program Files (x86)\\LibreOffice\\program\\soffice.exe']
                     : ['/usr/bin/soffice', '/usr/bin/libreoffice', '/usr/local/bin/soffice', '/opt/libreoffice/program/soffice']),
        ]);
        $profileUrl = 'file:///' . ltrim(str_replace('\\', '/', storage_path('app/libreoffice-profile')), '/');
        $lock = fopen(storage_path('app/libreoffice.lock'), 'c');
        $tried = [];
 
        foreach (array_unique($candidates) as $soffice) {
            if (!is_file($soffice)) continue;
            if ($win && str_ends_with(strtolower($soffice), '.exe') && is_file(substr($soffice, 0, -4) . '.com')) $soffice = substr($soffice, 0, -4) . '.com';
            if ($lock) flock($lock, LOCK_EX);
            [$code, $out] = $this->run([$soffice, "-env:UserInstallation={$profileUrl}", '--headless', '--norestore', '--nologo',
                '--convert-to', 'pdf', '--outdir', $outDir, $xlsx], 180);
            for ($i = 0; $i < 40 && !is_file($pdf); $i++) usleep(250000);
            if ($lock) flock($lock, LOCK_UN);
            if (is_file($pdf) && filesize($pdf) > 0) {
                if ($lock) fclose($lock);
                @unlink($xlsx);
                return $pdf;
            }
            $tried[] = "{$soffice}: exit {$code} " . trim(mb_substr($out, 0, 300));
        }
        if ($lock) fclose($lock);
        @unlink($xlsx);
        abort(response()->json(['message' => "Couldn't make the PDF (LibreOffice).", 'tried' => $tried], 422));
    }
private ?string $poLogoTmp = null;
 
    /** the account's logo from S3 (Company_logo/{caid}-{file}) → temp file for the sheet, null when none */
    private function poLogo(?object $a): ?string
    {
        $file = trim((string) ($a->logo ?? ''));
        if (!$a || $file === '') return null;
        try {
            $disk = \Illuminate\Support\Facades\Storage::disk('s3');
            foreach (["Company_logo/{$a->id}-{$file}", "Company_logo/{$file}"] as $key) {
                if (!$disk->exists($key)) continue;
                $tmp = $this->tempFile(strtolower(pathinfo($file, PATHINFO_EXTENSION)) ?: 'png');
                file_put_contents($tmp, $disk->get($key));
                $this->poLogoTmp = $tmp;
                return $tmp;
            }
        } catch (\Throwable $e) {
            report($e);
        }
        return null;
    }
 
    /** name of a barangay / city / province id (first name-like column that exists) */
    private function poPlace(string $table, $id, array $cols): ?string
    {
        if (!$id || !\Illuminate\Support\Facades\Schema::hasTable($table)) return null;
        $have = \Illuminate\Support\Facades\Schema::getColumnListing($table);
        foreach ($cols as $c) if (in_array($c, $have, true)) return \Illuminate\Support\Facades\DB::table($table)->where('id', $id)->value($c);
        return null;
    }
 
    /** PURCHASE ORDER FORM — columns A..I, letter portrait */
    private function poSheet(array $p): Spreadsheet
    {
        $ss = new Spreadsheet();
        $ss->getProperties()->setCustomProperty('pdfAsIs', true);   // pdfLayout leaves this one as it is
        $sh = $ss->getActiveSheet();
        $sh->setTitle('PURCHASE ORDER');
        // default font Arial 10 (on every Windows; 1 column unit = 7px like Excel) → same widths on any PC,
        // and the logo can be centered. The cells themselves use Lexend Deca 8.
        $ss->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $sh->getStyle('A1:I120')->getFont()->setName('Lexend Deca')->setSize(8);
        $sh->setShowGridlines(false);
 
        foreach (['A' => 15, 'B' => 13, 'C' => 8, 'D' => 9, 'E' => 18, 'F' => 4, 'G' => 17, 'H' => 5, 'I' => 16] as $col => $w) {
            $sh->getColumnDimension($col)->setWidth($w);
        }
        $thin = ['borderStyle' => Border::BORDER_THIN];
        $med  = ['borderStyle' => Border::BORDER_MEDIUM];
        $txt  = fn (string $cell, $v) => $sh->setCellValueExplicit($cell, (string) $v, DataType::TYPE_STRING);
        $bold = fn (string $range, float $size = 8) => $sh->getStyle($range)->getFont()->setBold(true)->setSize($size);
        $num  = fn (string $cell, float $v) => $sh->setCellValue($cell, $v)->getStyle($cell)->getNumberFormat()->setFormatCode('#,##0.00');
 
        // ---------- header ----------
        $sh->getRowDimension(1)->setRowHeight(8);
        $sh->mergeCells('A2:I2');
        $sh->getRowDimension(2)->setRowHeight(48);
        if (!empty($p['logo']) && ($size = @getimagesize($p['logo']))) {
            // the account's logo, centered (max 60px high, max 520px wide)
            $h = 60;
            $w = (int) round($size[0] * $h / max(1, $size[1]));
            if ($w > 520) { $w = 520; $h = (int) round($size[1] * $w / max(1, $size[0])); }
            // center: work in column units, anchor the picture in the column where its left edge falls
            // (only the small offset inside that column is estimated, so it stays centered on any PC)
            $cols = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I'];
            $widths = array_map(fn ($c) => (float) $sh->getColumnDimension($c)->getWidth(), $cols);
            $pxPerUnit = 7.0;                                           // default font Arial 10: 1 unit = 7px
            $leftUnits = max(0, array_sum($widths) / 2 - ($w / $pxPerUnit) / 2);
            $anchor = 'A';
            $start = 0.0;
            foreach ($cols as $i => $c) {
                if ($start + $widths[$i] > $leftUnits) { $anchor = $c; break; }
                $start += $widths[$i];
            }
            $img = new \PhpOffice\PhpSpreadsheet\Worksheet\Drawing();
            $img->setPath($p['logo']);
            $img->setResizeProportional(false);
            $img->setWidth($w)->setHeight($h);
            $img->setCoordinates($anchor . '2');
            $img->setOffsetX((int) round(($leftUnits - $start) * $pxPerUnit));
            $img->setOffsetY(2);
            $img->setWorksheet($sh);
            $sh->getRowDimension(2)->setRowHeight(max(48, $h * 0.75 + 4));
        } else {
            $txt('A2', $p['company']);
            $bold('A2', 24);
            $sh->getStyle('A2')->getAlignment()->setHorizontal('center')->setVertical('center');
        }
        $sh->getRowDimension(3)->setRowHeight(8);
        $txt('A4', 'ADDRESS : ' . $p['address']);
        $txt('A5', 'CONTACT NO. ' . $p['contact']);
        $bold('A4:A5');
 
        // ---------- title bar ----------
        $sh->getRowDimension(6)->setRowHeight(8);
        $sh->getStyle('A7:I7')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('D9D9D9');
        $sh->mergeCells('C7:E7');
        $txt('C7', 'PURCHASE ORDER');
        $sh->getStyle('C7')->getFont()->setName('Lexend Deca')->setBold(true)->setSize(13);
        $sh->getStyle('C7')->getAlignment()->setHorizontal('center');
        $sh->mergeCells('F7:I7');
        $rt = new \PhpOffice\PhpSpreadsheet\RichText\RichText();
        $rt->createTextRun('NO.')->getFont()->setName('Lexend Deca')->setBold(true)->setSize(13);
        $red = $rt->createTextRun($p['no']);
        $red->getFont()->setName('Lexend Deca')->setBold(true)->setSize(13)->getColor()->setRGB('FF0000');
        $sh->setCellValue('F7', $rt);
        $sh->getStyle('F7')->getAlignment()->setHorizontal('right')->setShrinkToFit(true);
        $sh->getRowDimension(7)->setRowHeight(20);
        $sh->getRowDimension(8)->setRowHeight(6);
 
        // ---------- Supplier Information / SPECIFIC INSTRUCTION ----------
        $txt('B9', 'Supplier Information');
        $txt('I9', 'SPECIFIC INSTRUCTION');
        $bold('B9:I9');
        $sh->getStyle('B9')->getAlignment()->setHorizontal('center');
        $sh->getStyle('I9')->getAlignment()->setHorizontal('right');
        $sh->getStyle('A9')->getBorders()->getBottom()->applyFromArray($med);
        $sh->getStyle('C9:D9')->getBorders()->getBottom()->applyFromArray($med);
        $sh->getStyle('G9:H9')->getBorders()->getBottom()->applyFromArray($med);
        $sh->getStyle('I9')->getBorders()->getBottom()->applyFromArray($med);
 
        $left = [10 => ['Supplier:', $p['supplier']], 11 => ['Date Order :', $p['date']], 12 => ['Load Port :', ''], 13 => ['Mode of Payment:', ''], 14 => ['Attention:', '']];
        foreach ($left as $r => [$k, $v]) {
            $txt("A{$r}", $k);
            $bold("A{$r}");
            $sh->mergeCells("B{$r}:D{$r}");
            $txt("B{$r}", $v);
            $sh->getStyle("B{$r}:D{$r}")->getBorders()->getBottom()->applyFromArray($thin);
            $sh->getRowDimension($r)->setRowHeight(16);
        }
        $bold('B10');
        $sh->getStyle('B10:D14')->getAlignment()->setShrinkToFit(true);
        $sh->getStyle('A10:A14')->getAlignment()->setShrinkToFit(true);
        $sh->getStyle('G10:G13')->getAlignment()->setShrinkToFit(true);
        $right = [10 => 'PICK UP BASIS', 11 => 'DELIVER BASIS', 13 => 'CHECK DUE DATE'];
        foreach ($right as $r => $k) {
            $txt("G{$r}", $k);
            $txt("H{$r}", ':');
            $bold("G{$r}:H{$r}");
            $sh->getStyle("I{$r}")->getBorders()->getBottom()->applyFromArray($thin);
        }
        $sh->getStyle('I14')->getBorders()->getBottom()->applyFromArray($thin);
        $sh->getRowDimension(15)->setRowHeight(6);
        // the two boxes (open top: the caption line is the top)
        foreach (['A10:D15', 'G10:I15'] as $box) {
            $b = $sh->getStyle($box)->getBorders();
            $b->getLeft()->applyFromArray($med);
            $b->getRight()->applyFromArray($med);
            $b->getBottom()->applyFromArray($med);
        }
        $sh->getStyle('A9')->getBorders()->getLeft()->applyFromArray($med);
        $sh->getStyle('D9')->getBorders()->getRight()->applyFromArray($med);
        $sh->getStyle('G9')->getBorders()->getLeft()->applyFromArray($med);
        $sh->getStyle('I9')->getBorders()->getRight()->applyFromArray($med);
 
        // ---------- gray band ----------
        $sh->getRowDimension(16)->setRowHeight(10);
        $sh->getStyle('A17:I17')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('C8C8C8');
        $sh->getRowDimension(17)->setRowHeight(9);
        $sh->getRowDimension(18)->setRowHeight(14);
 
        // ---------- items ----------
        $h = 19;
        $sh->mergeCells("A{$h}:B{$h}");
        $sh->mergeCells("D{$h}:E{$h}");
        $sh->mergeCells("H{$h}:I{$h}");
        foreach (['A' => 'Quantity', 'C' => 'Units', 'D' => 'Product Description', 'H' => 'Amount'] as $c => $t) $txt("{$c}{$h}", $t);
        $sh->mergeCells("F{$h}:G{$h}");
        $txt("F{$h}", 'Unit Price');
        $bold("A{$h}:I{$h}");
        $sh->getStyle("A{$h}:I{$h}")->getAlignment()->setHorizontal('center');
        $sh->getStyle("A{$h}:I{$h}")->getBorders()->getAllBorders()->applyFromArray($thin);
 
        $r = $h + 1;
        foreach ($p['lines'] as $l) {
            $sh->mergeCells("A{$r}:B{$r}");
            $num("A{$r}", $l['qty']);
            $txt("C{$r}", $l['unit']);
            $sh->mergeCells("D{$r}:E{$r}");
            $txt("D{$r}", $l['description']);
            $bold("D{$r}");
            $sh->getStyle("D{$r}")->getAlignment()->setShrinkToFit(true);
            $sh->mergeCells("F{$r}:G{$r}");
            $num("F{$r}", $l['price']);
            $txt("H{$r}", '=P=');
            $sh->getStyle("H{$r}")->getFont()->setBold(true)->setSize(6);
            $num("I{$r}", $l['amount']);
            $bold("I{$r}");
            $sh->getStyle("A{$r}:G{$r}")->getAlignment()->setHorizontal('center');
            $r++;
        }
        $r++;
        $sh->mergeCells("D{$r}:E{$r}");
        $txt("D{$r}", '**** NOTHING FOLLOWS****');
        $sh->getStyle("D{$r}")->getAlignment()->setHorizontal('center');
        $end = $r + 1;
        // column lines of the item table
        foreach (["A{$h}:B{$end}", "C{$h}:C{$end}", "D{$h}:E{$end}", "F{$h}:G{$end}", "H{$h}:I{$end}"] as $col) {
            $b = $sh->getStyle($col)->getBorders();
            $b->getLeft()->applyFromArray($thin);
            $b->getRight()->applyFromArray($thin);
        }
        $sh->getStyle("A{$end}:I{$end}")->getBorders()->getBottom()->applyFromArray($thin);
 
        // ---------- totals (right) + remarks / prepared by (left) ----------
        $r = $end + 4;
        $txt("G{$r}", 'Total Amount:');
        $bold("G{$r}");
        $txt("H{$r}", '=P=');
        $sh->getStyle("H{$r}")->getFont()->setBold(true)->setSize(6);
        $num("I{$r}", round(array_sum(array_column($p['lines'], 'amount')), 2));
        $sh->getStyle("I{$r}")->getFont()->setBold(true)->setSize(10)->setUnderline(\PhpOffice\PhpSpreadsheet\Style\Font::UNDERLINE_SINGLE);
        $note = $r;
        if ($p['remarks'] !== '') {
            $txt("A{$note}", 'Note/Remarks:');
            $bold("A{$note}");
            $sh->mergeCells('A' . ($note + 1) . ':E' . ($note + 2));
            $txt('A' . ($note + 1), $p['remarks']);
            $sh->getStyle('A' . ($note + 1))->getAlignment()->setWrapText(true)->setVertical('top');
        }
 
        $r += 2;
        $txt("G{$r}", 'Net of VAT');
        $num("I{$r}", $p['netOfVat']);
        $txt('A' . ($r + 1), 'PREPARED AND CONFIRMED BY:');
        $bold('A' . ($r + 1));
        if ($p['withhold'] > 0) {
            $r++;
            $txt("G{$r}", 'Withholding ' . $p['rate']);
            $sh->getStyle("G{$r}")->getFont()->setSize(7);
            $num("I{$r}", $p['withhold']);
        }
        $r++;
        $txt("G{$r}", 'Net of withholding');
        $num("I{$r}", $p['net']);
        $bold("G{$r}:I{$r}");
 
        $r += 2;
        $sh->mergeCells("A{$r}:B{$r}");
        $txt("A{$r}", $p['prepared']);
        $bold("A{$r}");
        $sh->getStyle("A{$r}")->getAlignment()->setHorizontal('center');
        $sh->getStyle("A{$r}:B{$r}")->getBorders()->getBottom()->applyFromArray($thin);
        $r++;
        $sh->mergeCells("A{$r}:B{$r}");
        $txt("A{$r}", 'SIGNATURE OVER PRINTED NAME');
        $sh->getStyle("A{$r}")->getFont()->setBold(true)->setSize(6);
        $sh->getStyle("A{$r}")->getAlignment()->setHorizontal('center');
        $last = $r + 1;
 
        $sh->getStyle("I1:I{$last}")->getAlignment()->setHorizontal('right');
        $sh->getStyle('I9')->getAlignment()->setHorizontal('right');
        $sh->getStyle("H{$h}")->getAlignment()->setHorizontal('center');
        $sh->getStyle("A1:I{$last}")->getBorders()->getOutline()->applyFromArray($med);
 
        $ps = $sh->getPageSetup();
        $ps->setOrientation(PageSetup::ORIENTATION_PORTRAIT)->setPaperSize(PageSetup::PAPERSIZE_LETTER);
        $ps->setPrintArea("A1:I{$last}");
        $ps->setFitToPage(true)->setFitToWidth(1)->setFitToHeight(0);
        $ps->setHorizontalCentered(true);
        $sh->getPageMargins()->setLeft(0.15)->setRight(0.15)->setTop(0.2)->setBottom(0.2)->setHeader(0)->setFooter(0);
        return $ss;
    }

    /* ======================= HR → Lending → loan document (like Loan_LN-0147.pdf) =======================
       GET /api/print/loan/{id}   → LOAN-{reference}.pdf (inline)
       company header · Loan Details · Notice · Repayment Schedule (no agreement / signatures) */
    public function loanPrint(Request $request, int $id)
    {
        try {
            $loan = \App\Models\LendingLoan::with('member', 'schedules')->findOrFail($id)->toArray();
            // ?format=xlsx → the same loan document as Excel
            if ($request->query('format') === 'xlsx') {
                $xlsx = $this->tempFile('xlsx');
                (new Xlsx($this->loanSheet($loan, $this->loanCompany($request))))->save($xlsx);
                return response()->download($xlsx, 'LOAN-' . ($loan['reference_no'] ?: $id) . '.xlsx',
                    ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend(true);
            }
            $pdf = $this->poToPdf($this->loanSheet($loan, $this->loanCompany($request)));
            return response()->download($pdf, 'LOAN-' . ($loan['reference_no'] ?: $id) . '.pdf', ['Content-Type' => 'application/pdf'], 'inline')
                ->deleteFileAfterSend(true);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface | \Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'Loan print failed: ' . $e->getMessage()], 422);
        }
    }

    /** name · address · phone of the business account (same as the PO header) */
    private function loanCompany(Request $request): array
    {
        // $caid = $this->caidFor($request);
        // $a = $caid ? \Illuminate\Support\Facades\DB::table('m_client_account')->where('id', $caid)->first() : null;
        // $address = $a ? collect([
        //     $a->street ?? null,
        //     $this->poPlace('m_barangay', $a->brgy_id ?? null, ['barangay', 'name', 'description']),
        //     $this->poPlace('m_city_mun', $a->city_id ?? null, ['city_mun', 'citymun', 'name', 'description']),
        //     $this->poPlace('m_province', $a->province_id ?? null, ['province', 'name', 'description']),
        // ])->map(fn ($x) => trim((string) $x))->filter()->implode(', ') : '';
        // $phone = $a ? collect([$a->phone_num ?? null, $a->tell_num ?? null])->map(fn ($x) => trim((string) $x))->filter()->implode(' / ') : '';
        // return ['name' => (string) ($a->trade_name ?? ''), 'address' => $address, 'phone' => $phone];
        return ['name' => 'IGB lending', 'address' => 'Purok-2, Catuan Lunao 9014 Gingoog City, Philippines', 'phone' => '0953 507 8239'];
    }

    /** the loan document — columns A..F, A4 portrait */
    private function loanSheet(array $l, array $co): Spreadsheet
    {
        $ss = new Spreadsheet();
        $sh = $ss->getActiveSheet();
        $sh->setTitle('Loan');
        $sh->setShowGridlines(false);
        $ss->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        foreach (['A' => 6, 'B' => 14, 'C' => 14, 'D' => 12, 'E' => 14, 'F' => 14, 'G' => 13, 'H' => 11] as $col => $w) $sh->getColumnDimension($col)->setWidth($w);

        $txt = fn (string $cell, $v) => $sh->setCellValueExplicit($cell, (string) $v, DataType::TYPE_STRING);
        $peso = fn ($v) => '₱' . number_format((float) $v, 2);
        $gray = '6B7280'; $line = 'D1D5DB';
        $hline = fn (string $range) => $sh->getStyle($range)->getBorders()->getBottom()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB($line);

        $type = (string) ($l['interest_type'] ?? '');
        $freqWord = ['weekly' => 'Weekly', 'monthly' => 'Monthly', 'semi_monthly' => 'Bi-Monthly'][$l['due_frequency'] ?? ''] ?? ucfirst((string) ($l['due_frequency'] ?? ''));
        $rateNum = rtrim(rtrim(number_format((float) ($l['interest_rate'] ?? 0) * 100, 3), '0'), '.');
        $rateText = match ($type) {
            'fixed'     => $peso($l['fixed_interest'] ?? 0) . ' fixed',
            'per_day'   => "{$rateNum}% per day",
            'per_month' => "{$rateNum}% per month",
            default     => "{$rateNum}% {$freqWord}",
        };
        $method = ['flat' => 'FLAT', 'per_month' => 'PER MONTH', 'per_day' => 'PER DAY', 'fixed' => 'FIXED'][$type] ?? strtoupper($type);
        $dues = $l['schedules'] ?? [];
        $n = count($dues) ?: (int) (($l['dues'] ?? 0) ?: ($l['term_months'] ?? 0));
        $interest = (float) ($l['total_interest'] ?? max(0, (float) ($l['total_payable'] ?? 0) - (float) ($l['principal'] ?? 0)));
        $borrower = (string) ($l['member']['name'] ?? '');
        $first = $dues[0]['due_date'] ?? ($l['first_due_date'] ?? '');
        $perDue = $dues[0]['amount_due'] ?? ($l['amount_per_due'] ?? 0);
        $date = substr((string) (($l['date_released'] ?? null) ?: ($l['created_at'] ?? now('Asia/Manila'))), 0, 10);

        // ---------- header ----------
        $txt('A1', $co['name'] ?: 'Lending');
        $sh->getStyle('A1')->getFont()->setBold(true)->setSize(16);
        $sh->mergeCells('A1:E1');
        $txt('A2', $co['address']); $sh->mergeCells('A2:E2');
        $txt('A3', $co['phone']); $sh->mergeCells('A3:E3');
        $sh->getStyle('A2:A3')->getFont()->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF' . $gray));
        $sh->getStyle('A2')->getAlignment()->setWrapText(true);
        $txt('F1', 'Loan ID: ' . ($l['reference_no'] ?? '')); $sh->mergeCells('F1:H1');
        $txt('F2', 'Date: ' . $date); $sh->mergeCells('F2:H2');
        $sh->getStyle('F1:F2')->getAlignment()->setHorizontal('right');
        $sh->getStyle('F1')->getFont()->setBold(true);
        $sh->getRowDimension(1)->setRowHeight(24);
        $hline('A4:H4');

        // ---------- Loan Details ----------
        $r = 6;
        $txt("A{$r}", 'Loan Details');
        $sh->getStyle("A{$r}")->getFont()->setBold(true)->setSize(12)->getColor()->setRGB('374151');
        $r++;
        $details = [
            ['Borrower:', $borrower],
            ['Amount:', $peso($l['principal'] ?? 0)],
            ['Interest Rate:', $rateText],
            ['Installments:', (string) $n],
            ['Frequency:', $freqWord],
            ['Method:', $method],
            ['Total Interest:', $peso($interest)],
            ['Purpose:', strtoupper((string) ($l['purpose'] ?? ''))],
            ['Status:', ucfirst((string) ($l['status'] ?? ''))],
            ['Total Payable:', $peso($l['total_payable'] ?? 0)],
            ['Total Paid:', $peso($l['total_paid'] ?? 0)],
            ['Balance:', $peso($l['balance'] ?? 0)],
            ['Next Due:', ($nx = collect($dues)->first(fn ($d) => ($d['status'] ?? '') !== 'paid'))
                ? $peso($nx['amount_due']) . ' on ' . \Carbon\Carbon::parse($nx['due_date'])->format('M d, Y') : 'None (fully paid)'],
        ];
        if (($l['co_maker'] ?? '') !== '' && $l['co_maker'] !== null) $details[] = ['Co-maker:', (string) $l['co_maker']];
        foreach ($details as [$k, $v]) {
            $txt("A{$r}", $k); $sh->mergeCells("A{$r}:C{$r}");
            $txt("D{$r}", $v); $sh->mergeCells("D{$r}:H{$r}");
            if ($k === 'Balance:') $sh->getStyle("D{$r}")->getFont()->setSize(12)->getColor()->setRGB('2563EB');
            $sh->getStyle("A{$r}")->getFont()->getColor()->setRGB($gray);
            $sh->getStyle("D{$r}")->getFont()->setBold(true);
            $sh->getStyle("A{$r}:H{$r}")->getAlignment()->setVertical('center');
            $hline("A{$r}:H{$r}");
            $sh->getRowDimension($r)->setRowHeight(19);
            $r++;
        }

        // ---------- Notice ----------
        if ($type === 'flat') {
            $r++;
            $txt("A{$r}", "Notice: FLAT RATE: {$rateNum}% {$freqWord} interest on original amount. Total interest: ₱" . number_format($interest, 2, '.', ''));
            $sh->mergeCells("A{$r}:H{$r}");
            $sh->getStyle("A{$r}")->getAlignment()->setWrapText(true)->setVertical('center');
            $sh->getStyle("A{$r}:H{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FEF9C3');
            $sh->getStyle("A{$r}")->getBorders()->getLeft()->setBorderStyle(Border::BORDER_THICK)->getColor()->setRGB('EAB308');
            $sh->getStyle("A{$r}")->getFont()->setSize(9)->getColor()->setRGB('713F12');
            $sh->getRowDimension($r)->setRowHeight(24);
            $r++;
        }

        // ---------- Repayment Schedule ----------
        $r++;
        $txt("A{$r}", 'Repayment Schedule');
        $sh->mergeCells("A{$r}:H{$r}");
        $sh->getStyle("A{$r}")->getFont()->setBold(true)->setSize(12)->getColor()->setRGB('374151');
        $sh->getStyle("A{$r}")->getAlignment()->setHorizontal('center');
        $r++;
        $head = $r;
        foreach (['#', 'Due Date', 'Principal', 'Interest', 'Payment Due', 'Remaining', 'Paid', 'Status'] as $c => $t) $txt(Coordinate::stringFromColumnIndex($c + 1) . $r, $t);
        $sh->getStyle("A{$r}:H{$r}")->applyFromArray([
            'font'      => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E3A8A']],
            'alignment' => ['vertical' => 'center'],
        ]);
        $sh->getStyle("A{$r}:B{$r}")->getAlignment()->setHorizontal('center');
        $sh->getStyle("C{$r}:G{$r}")->getAlignment()->setHorizontal('right');
        $sh->getStyle("H{$r}")->getAlignment()->setHorizontal('center');
        $sh->getRowDimension($r)->setRowHeight(22);
        $r++;
        $first1 = $r;
        $left = (float) ($l['principal'] ?? 0);
        $tp = $ti = $ta = 0.0;
        foreach ($dues as $i => $d) {
            $left = round($left - (float) $d['principal_due'], 2);
            $last = $i === count($dues) - 1;
            $txt("A{$r}", (string) $d['due_no']);
            $txt("B{$r}", \Carbon\Carbon::parse($d['due_date'])->format('M d, Y'));
            $txt("C{$r}", $peso($d['principal_due']));
            $txt("D{$r}", $peso($d['interest_due']));
            $txt("E{$r}", $peso($d['amount_due']));
            $txt("F{$r}", $peso($last ? 0 : max(0, $left)));          // fully paid after the last due (no ₱0.02 left from rounding)
            $txt("G{$r}", $peso($d['amount_paid'] ?? 0));
            $st = (string) ($d['status'] ?? '');
            $txt("H{$r}", ucfirst($st));
            [$sbg, $sfg] = ['paid' => ['DCFCE7', '15803D'], 'partial' => ['FFEDD5', 'C2410C'], 'unpaid' => ['FEE2E2', 'B91C1C']][$st] ?? ['F1F5F9', '475569'];
            $tpd = ($tpd ?? 0) + (float) ($d['amount_paid'] ?? 0);
            $tp += (float) $d['principal_due']; $ti += (float) $d['interest_due']; $ta += (float) $d['amount_due'];
            if ($i % 2) $sh->getStyle("A{$r}:G{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F3F6FB');
            $sh->getStyle("H{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($sbg);
            $sh->getStyle("H{$r}")->getFont()->setBold(true)->getColor()->setRGB($sfg);
            $sh->getRowDimension($r)->setRowHeight(20);
            $r++;
        }
        if (!$dues) { $txt("A{$r}", 'The schedule is made when the money is released.'); $sh->mergeCells("A{$r}:H{$r}"); $r++; }
        else {
            $txt("A{$r}", 'Total'); $sh->mergeCells("A{$r}:B{$r}");
            $txt("C{$r}", $peso($tp)); $txt("D{$r}", $peso($ti)); $txt("E{$r}", $peso($ta)); $txt("G{$r}", $peso($tpd ?? 0));
            $sh->getStyle("A{$r}:H{$r}")->applyFromArray([
                'font'    => ['bold' => true],
                'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E0E7FF']],
                'borders' => ['top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '1E3A8A']]],
            ]);
            $sh->getRowDimension($r)->setRowHeight(22);
            $r++;
        }
        $sh->getStyle("A{$first1}:B" . ($r - 1))->getAlignment()->setHorizontal('center');
        $sh->getStyle("C{$first1}:G" . ($r - 1))->getAlignment()->setHorizontal('right');
        $sh->getStyle("H{$first1}:H" . ($r - 1))->getAlignment()->setHorizontal('center');
        $sh->getStyle("A{$head}:H" . ($r - 1))->getAlignment()->setVertical('center');
        $sh->getStyle("A{$first1}:H" . ($r - 1))->getFont()->setSize(10);
        $sh->getStyle("A{$head}:H" . ($r - 1))->getBorders()->getOutline()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
        $sh->getStyle("A{$first1}:H" . ($r - 1))->getBorders()->getHorizontal()->setBorderStyle(Border::BORDER_HAIR)->getColor()->setRGB('E2E8F0');
        $sh->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($head, $head);

        $sh->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_A4)->setOrientation(PageSetup::ORIENTATION_PORTRAIT)->setFitToWidth(1)->setFitToHeight(0);
        $sh->getPageMargins()->setTop(0.7)->setBottom(0.6)->setLeft(0.75)->setRight(0.75);
        return $ss;
    }

    /* ======================= HR → Payroll → Payslip / DTR =======================
       GET  /api/print/payslip?run={runId}&items=1,2,3   → PAYSLIP-{code}.pdf   (one page per employee)
       GET  /api/print/dtr?run={runId}&items=1,2,3       → DTR-{code}.pdf       (one page per employee)
       POST /api/print/payslip/email   { run, items: [..] }
            → each employee gets HIS OWN payslip PDF at the email on his profile (m_employee.email_address),
              sent with the app mailer (Brevo) · no email = skipped */
    public function payslipPrint(Request $request)
    {
        return $this->payrollPdf($request, 'payslip');
    }

    public function dtrPrint(Request $request)
    {
        return $this->payrollPdf($request, 'dtr');
    }

    public function payslipEmail(Request $request)
    {
        @set_time_limit(900);
        $kind = $request->input('kind') === 'dtr' ? 'dtr' : 'payslip';     // Email payslip · Email DTR (separate)
        $label = $kind === 'dtr' ? 'DTR' : 'Payslip';
        try {
            [$run, $items] = $this->payrollItems($request);
            $sent = []; $skipped = []; $failed = [];
            foreach ($items as $item) {
                $e = $item->employee;
                $name = trim(($e->last_name ?? '') . ', ' . ($e->first_name ?? ''), ', ');
                $to = trim((string) ($e->email_address ?? ''));
                if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) { $skipped[] = $name; continue; }
                $pdf = null;
                try {
                    $ss = new Spreadsheet();
                    $ss->removeSheetByIndex(0);
                    $kind === 'dtr' ? $this->dtrSheet($ss, $run, $item, 0) : $this->payslipSheet($ss, $run, $item, 0);
                    $pdf = $this->poToPdf($ss);
                    $file = strtoupper($kind) . '-' . $run->code . '-' . preg_replace('/[^A-Za-z0-9]+/', '_', $name) . '.pdf';
                    $period = \Carbon\Carbon::parse($run->period_from)->format('M d') . ' – ' . \Carbon\Carbon::parse($run->period_to)->format('M d, Y');
                    $body = 'Hi ' . trim((string) ($e->first_name ?? '')) . ",\n\n"
                        . "Attached is your " . ($kind === 'dtr' ? 'daily time record (DTR)' : 'payslip') . " for {$run->code} ({$period}), pay date " . \Carbon\Carbon::parse($run->pay_date)->format('M d, Y') . ".\n\n"
                        . "Please keep it private. If something is wrong, tell HR.\n";
                    \Illuminate\Support\Facades\Mail::raw($body, function ($m) use ($to, $run, $period, $pdf, $file, $label) {
                        $m->to($to)->subject("{$label} {$run->code} · {$period}")->attach($pdf, ['as' => $file, 'mime' => 'application/pdf']);
                    });
                    $sent[] = $name;
                } catch (\Throwable $x) {
                    report($x);
                    $failed[] = $name . ' (' . mb_substr($x->getMessage(), 0, 180) . ')';   // the reason, so it can be fixed
                } finally {
                    if ($pdf) @unlink($pdf);
                }
            }
            $msg = count($sent) . ' ' . $label . '(s) sent.'
                . ($skipped ? ' No email: ' . implode('; ', $skipped) . '.' : '')
                . ($failed ? ' Not sent: ' . implode('; ', $failed) . '.' : '');
            return response()->json(['message' => $msg, 'sent' => $sent, 'skipped' => $skipped, 'failed' => $failed]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface | \Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'Payslips not sent: ' . $e->getMessage()], 422);
        }
    }

    /** the run + the ticked payroll items (employee A → Z) */
    private function payrollItems(Request $request): array
    {
        $d = $request->validate(['run' => ['required', 'integer'], 'items' => ['required']]);
        $ids = is_array($d['items']) ? $d['items'] : explode(',', (string) $d['items']);
        $ids = array_values(array_filter(array_map('intval', $ids)));
        abort_if(!$ids, 422, 'Tick at least one employee.');
        $run = \App\Models\PayrollRun::findOrFail($d['run']);
        $items = \App\Models\PayrollItem::with('employee', 'lines')->where('payroll_run_id', $run->id)->whereIn('id', $ids)->get()
            ->sortBy(fn ($i) => mb_strtolower(($i->employee->last_name ?? '') . ' ' . ($i->employee->first_name ?? '')))->values();
        abort_if($items->isEmpty(), 404, 'No payslip found for the ticked employees.');
        return [$run, $items];
    }

    private function payrollPdf(Request $request, string $kind)
    {
        try {
            [$run, $items] = $this->payrollItems($request);
            $ss = new Spreadsheet();
            $ss->removeSheetByIndex(0);
            foreach ($items as $n => $item) {
                $kind === 'dtr' ? $this->dtrSheet($ss, $run, $item, $n) : $this->payslipSheet($ss, $run, $item, $n);
            }
            $pdf = $this->poToPdf($ss);
            return response()->download($pdf, strtoupper($kind) . '-' . $run->code . '.pdf', ['Content-Type' => 'application/pdf'], 'inline')
                ->deleteFileAfterSend(true);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface | \Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => strtoupper($kind) . ' print failed: ' . $e->getMessage()], 422);
        }
    }

    /** company of the employee (m_client_account) → name + address */
    private function payrollCompany($e): array
    {
        $a = !empty($e->company_caid) ? \Illuminate\Support\Facades\DB::table('m_client_account')->where('id', $e->company_caid)->first() : null;
        if (!$a) return ['name' => '', 'address' => ''];
        $address = collect([
            $a->street ?? null,
            $this->poPlace('m_barangay', $a->brgy_id ?? null, ['barangay', 'name', 'description']),
            $this->poPlace('m_city_mun', $a->city_id ?? null, ['city_mun', 'citymun', 'name', 'description']),
            $this->poPlace('m_province', $a->province_id ?? null, ['province', 'name', 'description']),
        ])->map(fn ($x) => trim((string) $x))->filter()->implode(', ');
        return ['name' => (string) ($a->trade_name ?? ''), 'address' => $address];
    }

    /** company header picture (logo · name · TIN · address · phones · QR) on top of the payslip / DTR
        resources/report-templates/payslip-header.png · 5 rows are added on top for it · false = no picture → text header */
    private function payrollHeader(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sh, int $widthPx): bool
    {
        $file = $this->template('payslip-header.png');
        if (!is_file($file)) return false;
        [$w, $h] = getimagesize($file) ?: [0, 0];
        if (!$w) return false;
        $sh->insertNewRowBefore(1, 5);
        $heightPx = (int) round($widthPx * $h / $w);
        $rowPt = round(($heightPx * 0.75 + 6) / 5, 2);                  // 5 rows hold the picture (+ a little space under it)
        for ($i = 1; $i <= 5; $i++) $sh->getRowDimension($i)->setRowHeight($rowPt);
        $d = new \PhpOffice\PhpSpreadsheet\Worksheet\Drawing();
        $d->setName('Header')->setPath($file)->setCoordinates('A1')->setOffsetX(2)->setOffsetY(2);
        $d->setResizeProportional(true);
        $d->setWidth($widthPx);
        $d->setWorksheet($sh);
        $sh->getStyle('A5:' . $sh->getHighestColumn() . '5')->getBorders()->getBottom()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('111827');
        return true;
    }

    /** sheet title: unique, max 31 characters */
    private function payrollTitle(string $prefix, $item, int $n): string
    {
        $last = preg_replace('/[^A-Za-z0-9 ]/', '', (string) ($item->employee->last_name ?? 'Emp'));
        return mb_substr(($n + 1) . " {$prefix} {$last}", 0, 31);
    }

    /* ---------- PAYSLIP — columns A..F, A4 portrait ---------- */
    private function payslipSheet(Spreadsheet $ss, $run, $item, int $n): void
    {
        $sh = new \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet($ss, $this->payrollTitle('Payslip', $item, $n));
        $ss->addSheet($sh);
        $ss->getProperties()->setCustomProperty('pdfAsIs', true);
        $sh->setShowGridlines(false);
        $sh->getParent()->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        // foreach (['A' => 26, 'B' => 16, 'C' => 4, 'D' => 26, 'E' => 16, 'F' => 2] as $col => $w) $sh->getColumnDimension($col)->setWidth($w);
        // wider value columns: names, periods and ID numbers fit (they were cut off)
        foreach (['A' => 24, 'B' => 32, 'C' => 3, 'D' => 22, 'E' => 32, 'F' => 2] as $col => $w) $sh->getColumnDimension($col)->setWidth($w);

        $e = $item->employee;
        $co = $this->payrollCompany($e);
        $txt = fn (string $cell, $v) => $sh->setCellValueExplicit($cell, (string) $v, DataType::TYPE_STRING);
        $num = fn (string $cell, $v) => $sh->setCellValue($cell, round((float) $v, 2));
        $money = '#,##0.00';
        $gray = '6B7280'; $line = 'D1D5DB'; $blue = '1E3A8A';
        $hline = fn (string $range) => $sh->getStyle($range)->getBorders()->getBottom()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB($line);
        $d = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('M d, Y') : '';
        $name = strtoupper(trim(($e->last_name ?? '') . ', ' . ($e->first_name ?? '') . ' ' . ($e->middle_name ?? ''), ', '));

        // ---------- header ----------
        $txt('A1', $co['name'] ?: 'PAYSLIP'); $sh->mergeCells('A1:C1');
        $sh->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sh->getStyle('A1')->getAlignment()->setWrapText(true)->setVertical('center');
        $txt('A2', $co['address']); $sh->mergeCells('A2:C2');
        $sh->getStyle('A2')->getFont()->setSize(9)->getColor()->setRGB($gray);
        $sh->getStyle('A2')->getAlignment()->setWrapText(true);
        $txt('D1', 'PAYSLIP'); $sh->mergeCells('D1:E1');
        $sh->getStyle('D1')->getFont()->setBold(true)->setSize(16)->getColor()->setRGB($blue);
        $txt('D2', $run->code); $sh->mergeCells('D2:E2');
        $sh->getStyle('D1:D2')->getAlignment()->setHorizontal('right');
        $sh->getRowDimension(1)->setRowHeight(mb_strlen($co['name']) > 40 ? 38 : 24);
        $sh->getRowDimension(2)->setRowHeight(26);
        $hline('A3:E3');

        // ---------- employee ----------
        $r = 5;
        $rate = $item->salary_type === 'monthly' ? number_format((float) $item->monthly_rate, 2) . ' / month' : number_format((float) $item->daily_rate, 2) . ' / day';
        $info = [
            ['Employee', $name, 'Period', $d($run->period_from) . ' – ' . $d($run->period_to)],
            ['Rate', $rate . ' (' . ($item->salary_type === 'monthly' ? 'monthly-paid' : 'daily-paid') . ')', 'Pay date', $d($run->pay_date)],
            ['Days worked', (float) $item->days_worked . ' · ' . (float) $item->days_absent . ' absent · ' . (float) $item->days_paid_leave . ' paid leave', 'Bank', trim(($item->bank_name ?? '') . ' ' . ($item->account_no ?? '')) ?: '—'],
            ['SSS / PhilHealth', ($e->sss_no ?: '—') . ' / ' . ($e->phic_no ?: '—'), 'Pag-IBIG / TIN', ($e->hdmf_no ?: '—') . ' / ' . ($e->tin ?: '—')],
        ];
        foreach ($info as [$k1, $v1, $k2, $v2]) {
            $txt("A{$r}", $k1); $txt("B{$r}", $v1);
            $txt("D{$r}", $k2); $txt("E{$r}", $v2);
            $sh->getStyle("A{$r}")->getFont()->setSize(9)->getColor()->setRGB($gray);
            $sh->getStyle("D{$r}")->getFont()->setSize(9)->getColor()->setRGB($gray);
            $sh->getStyle("B{$r}")->getFont()->setBold(true);
            $sh->getStyle("E{$r}")->getFont()->setBold(true);
            $sh->getStyle("E{$r}")->getAlignment()->setHorizontal('right');
            $sh->getStyle("B{$r}")->getAlignment()->setHorizontal('left')->setShrinkToFit(true);   // never cut off
            $sh->getStyle("E{$r}")->getAlignment()->setShrinkToFit(true);
            $sh->getRowDimension($r)->setRowHeight(17);
            $r++;
        }

        // ---------- earnings | deductions ----------
        $less = ['ABSENT', 'LATE_UT'];       // shown under deductions (as on the screen)
        $earn = $item->lines->where('kind', 'earning')->values();
        $ded = $item->lines->where('kind', 'deduction')->values();
        $emp = $item->lines->where('kind', 'employer')->values();
        $lessGross = (float) $ded->whereIn('code', $less)->sum('amount');
        $gross = (float) $item->gross_pay + $lessGross;
        $totalDed = (float) $item->total_deductions + $lessGross;

        $r++;
        $txt("A{$r}", 'EARNINGS'); $txt("D{$r}", 'DEDUCTIONS');
        $sh->getStyle("A{$r}:E{$r}")->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $blue]]]);
        $sh->getStyle("C{$r}")->getFill()->setFillType(Fill::FILL_NONE);
        $sh->getRowDimension($r)->setRowHeight(20);
        $r++;
        $top = $r;
        $rows = max(count($earn), count($ded), 1);
        for ($i = 0; $i < $rows; $i++) {
            if ($l = $earn[$i] ?? null) { $txt("A{$r}", $l->description); $num("B{$r}", $l->amount); }
            if ($l = $ded[$i] ?? null) {
                $txt("D{$r}", $l->description . ($l->code === 'LATE_UT' && $l->quantity ? ' (' . (float) $l->quantity . ' min)' : ''));
                $num("E{$r}", $l->amount);
            }
            $hline("A{$r}:B{$r}"); $hline("D{$r}:E{$r}");
            $sh->getRowDimension($r)->setRowHeight(17);
            $r++;
        }
        if (!$ded->count()) $txt("D{$top}", 'None');
        $sh->getStyle("B{$top}:B{$r}")->getNumberFormat()->setFormatCode($money);
        $sh->getStyle("E{$top}:E{$r}")->getNumberFormat()->setFormatCode($money);
        $txt("A{$r}", 'Gross pay'); $num("B{$r}", $gross);
        $txt("D{$r}", 'Total deductions'); $num("E{$r}", $totalDed);
        $sh->getStyle("A{$r}:E{$r}")->getFont()->setBold(true);
        foreach (["A{$r}:B{$r}", "D{$r}:E{$r}"] as $rg) {
            $sh->getStyle($rg)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E0E7FF');
            $sh->getStyle($rg)->getBorders()->getTop()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB($blue);
        }
        $sh->getStyle("B{$r}")->getNumberFormat()->setFormatCode($money);
        $sh->getStyle("E{$r}")->getNumberFormat()->setFormatCode($money);
        $sh->getRowDimension($r)->setRowHeight(20);
        $r += 2;

        // ---------- paid by the company ----------
        if ($emp->count()) {
            $txt("A{$r}", 'PAID BY THE COMPANY · not deducted from the pay'); $sh->mergeCells("A{$r}:E{$r}");
            $sh->getStyle("A{$r}")->getFont()->setBold(true)->setSize(9)->getColor()->setRGB($gray);
            $r++;
            foreach ($emp as $l) {
                $txt("A{$r}", $l->description); $sh->mergeCells("A{$r}:D{$r}");
                $num("E{$r}", $l->amount);
                $sh->getStyle("E{$r}")->getNumberFormat()->setFormatCode($money);
                $sh->getStyle("A{$r}:E{$r}")->getFont()->setSize(9);
                $hline("A{$r}:E{$r}");
                $r++;
            }
            $r++;
        }

        // ---------- net pay ----------
        $txt("A{$r}", number_format($gross, 2) . ' gross − ' . number_format($totalDed, 2) . ' deductions'); $sh->mergeCells("A{$r}:C{$r}");
        $sh->getStyle("A{$r}")->getFont()->setSize(9)->getColor()->setRGB($gray);
        $txt("D{$r}", 'NET PAY'); $num("E{$r}", $item->net_pay);
        $sh->getStyle("A{$r}:E{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EFF6FF');
        $sh->getStyle("D{$r}")->getFont()->setBold(true)->getColor()->setRGB($blue);
        $sh->getStyle("D{$r}")->getAlignment()->setHorizontal('right');
        $sh->getStyle("E{$r}")->getFont()->setBold(true)->setSize(14)->getColor()->setRGB($blue);
        $sh->getStyle("E{$r}")->getNumberFormat()->setFormatCode($money);
        $sh->getStyle("A{$r}:E{$r}")->getAlignment()->setVertical('center');
        $sh->getRowDimension($r)->setRowHeight(28);
        $r += 3;

        // ---------- acknowledgement ----------
        $txt("A{$r}", 'I hereby acknowledge receipt of the amount stated as full compensation for services rendered.'); $sh->mergeCells("A{$r}:E{$r}");
        $sh->getStyle("A{$r}")->getFont()->setSize(9)->getColor()->setRGB($gray);
        $r += 3;
        $sh->getStyle("D{$r}:E{$r}")->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN);
        $txt("D{$r}", 'Signature over printed name'); $sh->mergeCells("D{$r}:E{$r}");
        $sh->getStyle("D{$r}")->getAlignment()->setHorizontal('center');
        $sh->getStyle("D{$r}")->getFont()->setSize(9)->getColor()->setRGB($gray);

        // amounts right-aligned from the earnings down (the employee info above keeps its own alignment)
        $sh->getStyle("B{$top}:B{$r}")->getAlignment()->setHorizontal('right');
        $sh->getStyle("E{$top}:E{$r}")->getAlignment()->setHorizontal('right');
        // company header picture on top: the company name / address text (now A6 / A7) is in the picture already
        if ($this->payrollHeader($sh, 820)) { $sh->setCellValue('A6', ''); $sh->setCellValue('A7', ''); $sh->getRowDimension(6)->setRowHeight(24); }
        $sh->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_A4)->setOrientation(PageSetup::ORIENTATION_PORTRAIT)->setFitToPage(true)->setFitToWidth(1)->setFitToHeight(1);
        $sh->getPageMargins()->setTop(0.5)->setBottom(0.5)->setLeft(0.6)->setRight(0.6);
    }

    /* ---------- DTR (employee's daily computation) — columns A..L, A4 landscape ---------- */
    private function dtrSheet(Spreadsheet $ss, $run, $item, int $n): void
    {
        $sh = new \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet($ss, $this->payrollTitle('DTR', $item, $n));
        $ss->addSheet($sh);
        $ss->getProperties()->setCustomProperty('pdfAsIs', true);
        $sh->setShowGridlines(false);
        $sh->getParent()->getDefaultStyle()->getFont()->setName('Arial')->setSize(9);
        // wider SHIFT column (the shift name was cut off)
        // foreach (['A' => 13, 'B' => 24, 'C' => 8, 'D' => 8, 'E' => 8, 'F' => 8, 'G' => 8, 'H' => 9, 'I' => 11, 'J' => 9, 'K' => 10, 'L' => 20] as $col => $w) $sh->getColumnDimension($col)->setWidth($w);
        // wider than the paper on purpose: "fit to 1 page wide" then scales it to exactly the page width (full width, room in every column)
        foreach (['A' => 22, 'B' => 36, 'C' => 13, 'D' => 13, 'E' => 13, 'F' => 13, 'G' => 12, 'H' => 13, 'I' => 15, 'J' => 13, 'K' => 14, 'L' => 30] as $col => $w) $sh->getColumnDimension($col)->setWidth($w);

        $e = $item->employee;
        $txt = fn (string $cell, $v) => $sh->setCellValueExplicit($cell, (string) $v, DataType::TYPE_STRING);
        $num = fn (string $cell, $v) => $sh->setCellValue($cell, round((float) $v, 2));
        $money = '#,##0.00';
        $from = \Carbon\CarbonImmutable::parse($run->period_from)->toDateString();
        $to = \Carbon\CarbonImmutable::parse($run->period_to)->toDateString();
        $hourly = (float) $item->hourly_rate;
        $name = strtoupper(trim(($e->last_name ?? '') . ', ' . ($e->first_name ?? '') . ' ' . ($e->middle_name ?? ''), ', '));

        // ---------- header ----------
        $txt('A1', "EMPLOYEE'S DAILY TIME RECORD"); $sh->mergeCells('A1:F1');
        $sh->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $txt('A2', 'Payroll No.: ' . $run->code . '   ·   ' . \Carbon\Carbon::parse($from)->format('M d') . ' – ' . \Carbon\Carbon::parse($to)->format('M d, Y')); $sh->mergeCells('A2:F2');
        $txt('A3', 'Employee: ' . $name); $sh->mergeCells('A3:F3');
        $sh->getStyle('A3')->getFont()->setBold(true);
        $txt('G1', 'Salary (monthly): ' . number_format((float) $item->monthly_rate, 2)); $sh->mergeCells('G1:I1');
        $txt('G2', 'Per day: ' . number_format((float) $item->daily_rate, 2)); $sh->mergeCells('G2:I2');
        $txt('G3', 'Per hour: ' . number_format($hourly, 2) . ' · per min: ' . number_format($hourly / 60, 4)); $sh->mergeCells('G3:L3');
        $txt('J1', trim(($item->bank_name ?? '') ?: 'Account')); $sh->mergeCells('J1:L1');
        $txt('J2', (string) ($item->account_no ?? '')); $sh->mergeCells('J2:L2');
        $sh->getStyle('J1:J2')->getAlignment()->setHorizontal('right');
        $sh->getStyle('J1:J2')->getFont()->setBold(true);
        $txt('A4', 'I hereby acknowledge receipt of the amount stated as full compensation for services rendered.'); $sh->mergeCells('A4:I4');
        $sh->getStyle('A4')->getFont()->setSize(8)->setItalic(true);
        $txt('J4', 'Printed ' . now('Asia/Manila')->format('m/d/Y h:i A')); $sh->mergeCells('J4:L4');
        $sh->getStyle('J4')->getAlignment()->setHorizontal('right');
        $sh->getStyle('J4')->getFont()->setSize(8);

        // ---------- daily rows ----------
        $r = 6;
        $head = $r;
        foreach (['DATE', 'SHIFT', 'AM IN', 'AM OUT', 'PM IN', 'PM OUT', 'ABSENT', 'LATE (min)', 'UNDERTIME (min)', 'NIGHT DIFF (h)', 'OVERTIME (h)', 'REMARKS'] as $c => $t) {
            $txt(Coordinate::stringFromColumnIndex($c + 1) . $r, $t);
        }
        // table head: dark blue, white text (same look as the payslip)
        $sh->getStyle("A{$r}:L{$r}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 8, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E3A8A']],
            'alignment' => ['horizontal' => 'center', 'vertical' => 'center', 'wrapText' => true],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '1E3A8A']]],
        ]);
        $sh->getRowDimension($r)->setRowHeight(26);
        $r++;
        $first = $r;

        $att = \App\Models\Attendance::query()->with('shift:id,code,name')->where('employee_id', $e->id)->whereBetween('work_date', [$from, $to])->get()
            ->keyBy(fn ($a) => \Carbon\Carbon::parse($a->work_date)->toDateString());
        $ot = \App\Models\Overtime::query()->where('employee_id', $e->id)->where('status', 'approved')->whereBetween('work_date', [$from, $to])->get()
            ->groupBy(fn ($o) => \Carbon\Carbon::parse($o->work_date)->toDateString());
        $holidays = \App\Models\Holiday::query()->whereBetween('holiday_date', [$from, $to])->get()
            ->keyBy(fn ($h) => \Carbon\Carbon::parse($h->holiday_date)->toDateString());
        $calc = app(\App\Services\AttendanceCalculator::class);
        $shift = $calc->shiftOf($e);
        $time = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('H:i') : '';
        $tAbsent = $tLate = $tUnder = $tNd = $tOt = 0.0;

        for ($day = \Carbon\CarbonImmutable::parse($from); $day->lessThanOrEqualTo(\Carbon\CarbonImmutable::parse($to)); $day = $day->addDay()) {
            $key = $day->toDateString();
            $a = $att[$key] ?? null;
            $hol = $holidays[$key] ?? null;
            $type = $shift ? $calc->dayType($shift, $key) : 'regular';
            $worked = $a && (int) $a->worked_minutes > 0;
            $absent = !$worked && $type === 'regular' && !in_array((string) ($a->status ?? ''), ['on_leave', 'holiday', 'rest_day'], true) ? 1 : 0;
            $late = (int) ($a->late_minutes ?? 0);
            $under = (int) ($a->undertime_minutes ?? 0) + (int) ($a->overbreak_minutes ?? 0);
            $nd = round((int) ($a->night_diff_minutes ?? 0) / 60, 2);
            $otH = round((int) ($ot[$key] ?? collect())->sum('minutes') / 60, 2);
            $remark = $hol ? $hol->name : ($type === 'rest_day' ? 'Day off' : ((string) ($a->status ?? '') === 'on_leave' ? 'Leave ' . ($a->remarks ?? '') : (string) ($a->remarks ?? '')));

            $txt("A{$r}", $day->format('D, m/d/y'));
            $txt("B{$r}", $a?->shift?->name ?? ($type === 'rest_day' ? 'DO' : ($hol ? 'Holiday' : ($shift->name ?? ''))));
            $txt("C{$r}", $time($a->time_in ?? null)); $txt("D{$r}", $time($a->break_in ?? null));
            $txt("E{$r}", $time($a->break_out ?? null)); $txt("F{$r}", $time($a->time_out ?? null));
            $num("G{$r}", $absent); $num("H{$r}", $late); $num("I{$r}", $under); $num("J{$r}", $nd); $num("K{$r}", $otH);
            $txt("L{$r}", trim($remark));
            $tAbsent += $absent; $tLate += $late; $tUnder += $under; $tNd += $nd; $tOt += $otH;
            // day off / holiday: gray row · work days: white / light blue stripes · absent: red number
            if ($type !== 'regular' || $hol) {
                $sh->getStyle("A{$r}:L{$r}")->getFont()->getColor()->setRGB('6B7280');
                $sh->getStyle("A{$r}:L{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F1F5F9');
            } elseif (($r - $first) % 2) {
                $sh->getStyle("A{$r}:L{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F8FAFF');
            }
            if ($absent) $sh->getStyle("G{$r}")->getFont()->setBold(true)->getColor()->setRGB('B91C1C');
            if ($late > 0) $sh->getStyle("H{$r}")->getFont()->getColor()->setRGB('C2410C');
            $sh->getRowDimension($r)->setRowHeight(21);
            $r++;
        }
        $txt("A{$r}", 'TOTAL'); $sh->mergeCells("A{$r}:F{$r}");
        $num("G{$r}", $tAbsent); $num("H{$r}", $tLate); $num("I{$r}", $tUnder); $num("J{$r}", $tNd); $num("K{$r}", $tOt);
        $sh->getStyle("A{$r}:L{$r}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E0E7FF']],
        ]);
        $sh->getRowDimension($r)->setRowHeight(19);
        // grid on every cell, thick line above the total, outline around the table
        $sh->getStyle("A{$first}:L{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
        $sh->getStyle("A{$r}:L{$r}")->getBorders()->getTop()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB('1E3A8A');
        $sh->getStyle("A{$head}:L{$r}")->getBorders()->getOutline()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB('1E3A8A');
        $sh->getStyle("A{$first}:L{$r}")->getAlignment()->setVertical('center');
        $sh->getStyle("C{$first}:K{$r}")->getAlignment()->setHorizontal('center');
        $sh->getStyle("A{$r}")->getAlignment()->setHorizontal('right');
        // a little space inside the cells: text columns indented, bigger font
        // indent only works with an explicit left alignment (LibreOffice ignores it otherwise)
        $sh->getStyle("A{$first}:B" . ($r - 1))->getAlignment()->setHorizontal('left')->setIndent(1);
        $sh->getStyle("L{$first}:L" . ($r - 1))->getAlignment()->setHorizontal('left')->setIndent(1);
        $sh->getStyle("A{$first}:L{$r}")->getFont()->setSize(10);
        $sh->getStyle("A{$head}:L{$head}")->getFont()->setSize(9);
        $sh->getRowDimension($head)->setRowHeight(30);
        // zeros are left blank so the numbers that matter stand out
        $sh->getStyle("G{$first}:G{$r}")->getNumberFormat()->setFormatCode('0.##;-0.##;""');
        $sh->getStyle("H{$first}:I{$r}")->getNumberFormat()->setFormatCode('0;-0;""');
        $sh->getStyle("J{$first}:K{$r}")->getNumberFormat()->setFormatCode('0.00;-0.00;""');
        $r += 2;

        // ---------- pay summary: removed (the payslip has the pay) ----------
        /*
        $less = (float) $item->lines->where('kind', 'deduction')->whereIn('code', ['ABSENT', 'LATE_UT'])->sum('amount');
        $sum = [
            ['BASIC', $item->basic_pay], ['OVERTIME', $item->ot_pay], ['NIGHT DIFF', $item->night_diff_pay], ['HOLIDAY', $item->holiday_pay],
            ['LEAVE', $item->leave_pay], ['ALLOWANCE', $item->allowance], ['LATE / UT', $less], ['GROSS', $item->gross_pay],
            ['SSS', $item->sss_ee], ['PHIC', $item->philhealth_ee], ['HDMF', $item->pagibig_ee], ['LOANS', $item->loan_deduction],
            ['W/TAX', $item->withholding_tax], ['NET PAY', $item->net_pay],
        ];
        foreach (array_chunk($sum, 7) as $chunk) {
            $c = 1;
            foreach ($chunk as [$label, $val]) {
                $col = Coordinate::stringFromColumnIndex($c);
                $txt("{$col}{$r}", $label);
                $num($col . ($r + 1), $val);
                $c += 1;
            }
            $end = Coordinate::stringFromColumnIndex(count($chunk));
            $sh->getStyle("A{$r}:{$end}{$r}")->getFont()->setBold(true)->setSize(8);
            $sh->getStyle("A" . ($r + 1) . ":{$end}" . ($r + 1))->getNumberFormat()->setFormatCode($money);
            $sh->getStyle("A{$r}:{$end}" . ($r + 1))->getAlignment()->setHorizontal('center');
            $sh->getStyle("A{$r}:{$end}" . ($r + 1))->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
            $r += 2;
        }
        */

        if ($this->payrollHeader($sh, 1400)) $head += 5;                   // company header picture on top
        $sh->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($head, $head);
        $sh->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_A4)->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToPage(true)->setFitToWidth(1)->setFitToHeight(0);
        $sh->getPageMargins()->setTop(0.4)->setBottom(0.4)->setLeft(0.4)->setRight(0.4);
    }

    /* ======================= Lending → Dashboard → popup of one amount =======================
       GET /api/print/lending-dashboard/{key}?format=pdf|xlsx&q=   → LENDING-{Title}-{date}.pdf (inline) or .xlsx
       same rows as the popup (HRManagmentController::lendingDashboardDetail) · q = the popup's search */
    public function lendingDashPrint(Request $request, string $key)
    {
        $d = $request->validate(['format' => ['nullable', 'in:pdf,xlsx'], 'q' => ['nullable', 'string', 'max:100']]);
        $format = $d['format'] ?? 'pdf';
        try {
            $x = app(\App\Http\Controllers\Api\HRManagmentController::class)->lendingDashboardDetail($key)->getData(true);
            $q = mb_strtolower(trim((string) ($d['q'] ?? '')));
            $rows = array_values(array_filter($x['rows'], fn ($r) => $q === '' || str_contains(mb_strtolower(($r['reference_no'] ?? '') . ' ' . ($r['name'] ?? '')), $q)));
            $ss = $this->lendingDashSheet($x, $rows, $q !== '' ? $d['q'] : null);
            $base = 'LENDING-' . preg_replace('/[^A-Za-z0-9]+/', '_', $x['title']) . '-' . $x['as_of'];
            if ($format === 'xlsx') {
                $xlsx = $this->tempFile('xlsx');
                (new Xlsx($ss))->save($xlsx);
                return response()->download($xlsx, "{$base}.xlsx", ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                    ->deleteFileAfterSend(true);
            }
            $pdf = $this->poToPdf($ss);
            return response()->download($pdf, "{$base}.pdf", ['Content-Type' => 'application/pdf'], 'inline')->deleteFileAfterSend(true);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface | \Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            // where it broke: the throwing file:line + the first app/ frame (so the cause can be fixed straight away)
            $where = basename($e->getFile()) . ':' . $e->getLine();
            foreach ($e->getTrace() as $t) {
                if (!empty($t['file']) && str_contains(str_replace('\\', '/', $t['file']), '/app/')) { $where .= ' ← ' . basename($t['file']) . ':' . ($t['line'] ?? '?'); break; }
            }
            return response()->json(['message' => 'Lending print failed: ' . $e->getMessage() . ' · at ' . $where], 422);
        }
    }

    /** header picture · title · formula · table (blue header, stripes, grid) · total row */
    private function lendingDashSheet(array $x, array $rows, ?string $search): Spreadsheet
    {
        $ss = new Spreadsheet();
        $ss->getProperties()->setCustomProperty('pdfAsIs', true);
        $sh = $ss->getActiveSheet();
        $sh->setTitle(mb_substr(preg_replace('/[^A-Za-z0-9 ]/', '', $x['title']), 0, 31) ?: 'Lending');
        $sh->setShowGridlines(false);
        $ss->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);

        $cols = $x['columns'] ?: [['key' => 'label', 'label' => 'Item', 'type' => 'text'], ['key' => 'amount', 'label' => 'Amount', 'type' => 'money']];
        $n = count($cols);
        $last = Coordinate::stringFromColumnIndex(max($n, 3));
        $widths = ['ref' => 13, 'type' => 20, 'description' => 52, 'account' => 9, 'account_name' => 28, 'debit' => 15, 'credit' => 15, 'balance' => 16,
            'reference_no' => 13, 'name' => 30, 'label' => 46, 'interest' => 20, 'term' => 22, 'refs' => 34, 'status' => 11, 'pay_by' => 10, 'code' => 10];
        foreach ($cols as $i => $c) {
            $w = $widths[$c['key']] ?? (['money' => 17, 'int' => 10, 'date' => 14][$c['type']] ?? 14);
            $sh->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))->setWidth($w);
        }
        if (!$x['columns']) { $sh->getColumnDimension('A')->setWidth(44); $sh->getColumnDimension('B')->setWidth(6); $sh->getColumnDimension('C')->setWidth(18); }
        $money = '#,##0.00;-#,##0.00;""';
        $dateText = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('M d, Y') : '';

        // company header picture on top (resources/report-templates/payslip-header.png), when the file is there
        $wide = $n > 5;
        $r = $this->payrollHeader($sh, $wide ? 1040 : 720) ? 7 : 1;
        $sh->setCellValue("A{$r}", 'LENDING · ' . mb_strtoupper($x['title']));
        $sh->mergeCells("A{$r}:{$last}{$r}");
        $sh->getStyle("A{$r}")->getFont()->setBold(true)->setSize(14)->getColor()->setRGB('1E3A8A');
        $r++;
        $sh->setCellValue("A{$r}", 'As of ' . $dateText($x['as_of']) . ($search ? " · search: {$search}" : '') . ' · printed ' . now('Asia/Manila')->format('M d, Y h:i A'));
        $sh->mergeCells("A{$r}:{$last}{$r}");
        $sh->getStyle("A{$r}")->getFont()->setSize(9)->getColor()->setRGB('64748B');
        $r += 2;

        // how it is computed
        if (!empty($x['formula'])) {
            $f0 = $r;
            $result = 0.0;
            foreach ($x['formula'] as $i => $f) {
                $sign = $f['op'] === '−' ? -1 : 1;
                $result += $sign * (float) $f['amount'];
                $sh->setCellValue("A{$r}", ($i === 0 && $f['op'] === '+' ? '' : $f['op'] . '  ') . $f['label']);
                $sh->mergeCells("A{$r}:B{$r}");
                $sh->setCellValueExplicit("C{$r}", (float) $f['amount'], DataType::TYPE_NUMERIC);
                $r++;
            }
            $amtCol = 'C';
            $sh->setCellValueExplicit("A{$r}", '=  ' . ($x['title_total'] ?? $x['title']), DataType::TYPE_STRING);   // text, not an Excel formula
            $sh->mergeCells("A{$r}:B{$r}");
            $sh->setCellValueExplicit("{$amtCol}{$r}", round($result, 2), DataType::TYPE_NUMERIC);
            $sh->getStyle("A{$r}:{$amtCol}{$r}")->getFont()->setBold(true);
            $sh->getStyle("A{$r}:{$amtCol}{$r}")->getBorders()->getTop()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB('94A3B8');
            $sh->getStyle("{$amtCol}{$f0}:{$amtCol}{$r}")->getNumberFormat()->setFormatCode('#,##0.00');
            $sh->getStyle("{$amtCol}{$f0}:{$amtCol}{$r}")->getAlignment()->setHorizontal('right');
            $sh->getStyle("A{$f0}:{$amtCol}{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F8FAFC');
            $r += 2;
        }

        // receivable by year (Total Receivable popup): YEAR · PRINCIPAL · INTEREST · TOTAL
        //   cell by cell, no range borders · a problem here never stops the print
        if (!empty($x['years']) && is_array($x['years'])) {
            try {
                foreach (['YEAR', 'PRINCIPAL', 'INTEREST', 'TOTAL RECEIVABLE'] as $i => $h) {
                    $ref = Coordinate::stringFromColumnIndex($i + 1) . $r;
                    $sh->setCellValue($ref, $h);
                    $sh->getStyle($ref)->getFont()->setBold(true)->setSize(9);
                    $sh->getStyle($ref)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E2E8F0');
                    if ($i > 0) $sh->getStyle($ref)->getAlignment()->setHorizontal('right');
                }
                $r++;
                foreach ($x['years'] as $yr) {
                    if (!is_array($yr)) continue;
                    $sh->setCellValue("A{$r}", ($yr['year'] ?? '') . ' receivable');
                    foreach (['B' => 'principal', 'C' => 'interest', 'D' => 'total'] as $col => $k) {
                        $sh->setCellValueExplicit("{$col}{$r}", (float) ($yr[$k] ?? 0), DataType::TYPE_NUMERIC);
                        $sh->getStyle("{$col}{$r}")->getNumberFormat()->setFormatCode('#,##0.00');
                        $sh->getStyle("{$col}{$r}")->getAlignment()->setHorizontal('right');
                    }
                    $sh->getStyle("D{$r}")->getFont()->setBold(true);
                    $sh->getStyle("A{$r}:D{$r}")->getBorders()->getBottom()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
                    $r++;
                }
                $r++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // the rows
        if ($x['columns']) {
            $head = $r;
            foreach ($cols as $i => $c) $sh->setCellValue(Coordinate::stringFromColumnIndex($i + 1) . $r, mb_strtoupper($c['label']));
            $lastC = Coordinate::stringFromColumnIndex($n);
            $sh->getStyle("A{$r}:{$lastC}{$r}")->getFont()->setBold(true)->setSize(9)->getColor()->setRGB('FFFFFF');
            $sh->getStyle("A{$r}:{$lastC}{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1E40AF');
            $sh->getRowDimension($r)->setRowHeight(20);
            $r++;
            $first = $r;
            foreach ($rows as $k => $row) {
                foreach ($cols as $i => $c) {
                    $ref = Coordinate::stringFromColumnIndex($i + 1) . $r;
                    $v = $row[$c['key']] ?? null;
                    if ($c['type'] === 'money' || $c['type'] === 'int' || $c['type'] === 'bal') $sh->setCellValueExplicit($ref, (float) $v, DataType::TYPE_NUMERIC);
                    elseif ($c['type'] === 'date') $sh->setCellValue($ref, $dateText($v));
                    else $sh->setCellValueExplicit($ref, (string) ($v ?? ''), DataType::TYPE_STRING);
                }
                if ($k % 2 === 1) $sh->getStyle("A{$r}:{$lastC}{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F1F5F9');
                $r++;
            }
            if (!$rows) { $sh->setCellValue("A{$r}", 'None'); $r++; }
            if ($rows) $sh->setAutoFilter("A{$head}:{$lastC}" . ($r - 1));               // filter buttons on the headers, like the Excel
            // total row
            $sh->setCellValue("A{$r}", 'TOTAL · ' . count($rows) . ' row(s)');
            foreach ($cols as $i => $c) {
                if ($c['type'] !== 'money' && $c['type'] !== 'int') continue;
                $col = Coordinate::stringFromColumnIndex($i + 1);
                $sh->setCellValueExplicit("{$col}{$r}", round(array_sum(array_map(fn ($x) => (float) ($x[$c['key']] ?? 0), $rows)), 2), DataType::TYPE_NUMERIC);
            }
            $sh->getStyle("A{$r}:{$lastC}{$r}")->getFont()->setBold(true);
            $sh->getStyle("A{$r}:{$lastC}{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E0E7FF');
            $sh->getStyle("A{$r}:{$lastC}{$r}")->getBorders()->getTop()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB('1E40AF');
            foreach ($cols as $i => $c) {
                $col = Coordinate::stringFromColumnIndex($i + 1);
                if ($c['type'] === 'money' || $c['type'] === 'bal') $sh->getStyle("{$col}{$first}:{$col}{$r}")->getNumberFormat()->setFormatCode($c['type'] === 'bal' ? '#,##0.00;-#,##0.00;0.00' : $money);
                if ($c['type'] === 'int') $sh->getStyle("{$col}{$first}:{$col}{$r}")->getNumberFormat()->setFormatCode('#,##0;-#,##0;""');
                $sh->getStyle("{$col}{$head}:{$col}{$r}")->getAlignment()->setHorizontal(in_array($c['type'], ['money', 'int', 'bal'], true) ? 'right' : ($c['type'] === 'date' ? 'center' : 'left'));
                if (!in_array($c['type'], ['money', 'int', 'date', 'bal'], true)) $sh->getStyle("{$col}{$first}:{$col}{$r}")->getAlignment()->setIndent(1);
            }
            $sh->getStyle("A{$head}:{$lastC}{$r}")->getAlignment()->setVertical('center');
            $sh->getStyle("A{$head}:{$lastC}{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
            $sh->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($head, $head);
            $sh->freezePane('A' . ($head + 1));
        }

        $sh->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setOrientation($wide ? PageSetup::ORIENTATION_LANDSCAPE : PageSetup::ORIENTATION_PORTRAIT)
            ->setFitToPage(true)->setFitToWidth(1)->setFitToHeight(0);
        $sh->getPageMargins()->setTop(0.4)->setBottom(0.4)->setLeft(0.4)->setRight(0.4);
        return $ss;
    }

    /* ======================= Lending → Loans list (Per loan / Per borrower) =======================
       GET /api/print/lending-loans?view=loan|borrower&status=&q=&sort=&dir=&format=pdf|xlsx   → the whole list (every page) of the filter
       GET /api/print/lending-borrower/{memberId}?format=pdf|xlsx   → his loans (summed) + one loan document per loan */
    public function lendingLoansPrint(Request $request)
    {
        $d = $request->validate(['view' => ['nullable', 'in:loan,borrower,collection'], 'format' => ['nullable', 'in:pdf,xlsx'],
            'status' => ['nullable', 'string', 'max:20'], 'q' => ['nullable', 'string', 'max:100'], 'sort' => ['nullable', 'string', 'max:30'], 'dir' => ['nullable', 'in:asc,desc']]);
        $view = $d['view'] ?? 'loan';
        try {
            $status = (string) ($d['status'] ?? '');
            $q = trim((string) ($d['q'] ?? ''));
            $sub = trim(($status !== '' ? ucfirst($status) : 'All') . ($q !== '' ? " · search: {$q}" : ''));
            if ($view === 'borrower') {
                $req = Request::create('/', 'GET', ['all' => 1, 'status' => $status, 'q' => $q, 'sort' => $d['sort'] ?? '', 'dir' => $d['dir'] ?? '']);
                $res = app(\App\Http\Controllers\Api\HRManagmentController::class)->lendingBorrowers($req)->getData(true);
                $rows = array_map(fn ($r) => $r + ['kind' => ($r['member_type'] ?? '') === 'employee' ? 'Employee' : 'Outside'], $res['rows']);
                $x = ['title' => "Loans per borrower · {$sub}", 'as_of' => \App\Services\LendingCalculator::today(), 'formula' => [], 'rows' => $rows, 'columns' => [
                    ['key' => 'name', 'label' => 'Borrower', 'type' => 'text'], ['key' => 'code', 'label' => 'ID', 'type' => 'text'],
                    ['key' => 'loans', 'label' => 'Loans', 'type' => 'int'], ['key' => 'open_loans', 'label' => 'Open', 'type' => 'int'],
                    ['key' => 'refs', 'label' => 'Loan #', 'type' => 'text'], ['key' => 'last_released', 'label' => 'Last released', 'type' => 'date'],
                    ['key' => 'principal', 'label' => 'Principal', 'type' => 'money'], ['key' => 'total_payable', 'label' => 'Payable', 'type' => 'money'],
                    ['key' => 'total_paid', 'label' => 'Paid', 'type' => 'money'], ['key' => 'balance', 'label' => 'Balance', 'type' => 'money'],
                ]];
                $base = 'LOANS-PER-BORROWER';
            } else {
                $rows = $this->lendingLoanRows(fn ($w) => $w
                    ->when($status !== '', fn ($z) => $z->where('L.status', $status))
                    ->when($q !== '', fn ($z) => $z->where(fn ($y) => $y->where('L.reference_no', 'like', "%{$q}%")->orWhere('L.purpose', 'like', "%{$q}%")
                        ->orWhere('L.co_maker', 'like', "%{$q}%")->orWhere('L.collection_method', 'like', "%{$q}%")
                        ->orWhere('M.name', 'like', "%{$q}%")->orWhere('M.code', 'like', "%{$q}%"))), $d['sort'] ?? '', $d['dir'] ?? 'desc');
                // Loans tab "Per loan" → the UTANG sheet layout (No · Form # · Date requested · … · Per collection · One (1)% PR · Remarks)
                $view = 'collection';
                if ($view === 'collection') foreach ($rows as $i => &$row) { $row['no'] = $i + 1; $row['monthly_rate'] = number_format($row['monthly_rate'], 3); }
                unset($row);
                $x = ['title' => "Loans · {$sub}", 'as_of' => \App\Services\LendingCalculator::today(), 'formula' => [], 'rows' => $rows,
                    'columns' => $view === 'collection' ? $this->lendingCollectionCols() : $this->lendingLoanCols()];
                $base = 'LOANS';
            }
            return $this->lendingSend($this->lendingDashSheet($x, $x['rows'], null), $base . '-' . $x['as_of'], $d['format'] ?? 'pdf');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface | \Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'Loans print failed: ' . $e->getMessage()], 422);
        }
    }

    public function lendingBorrowerPrint(Request $request, int $memberId)
    {
        $format = $request->query('format') === 'xlsx' ? 'xlsx' : 'pdf';
        try {
            $m = \Illuminate\Support\Facades\DB::table('m_lending_member')->where('id', $memberId)->first();
            abort_unless($m, 404, 'Borrower not found.');
            $rows = $this->lendingLoanRows(fn ($w) => $w->where('L.member_id', $memberId), '', 'desc');
            $x = ['title' => 'Borrower · ' . $m->name . ($m->code ? " · {$m->code}" : ''), 'as_of' => \App\Services\LendingCalculator::today(),
                'formula' => [], 'rows' => $rows, 'columns' => array_values(array_filter($this->lendingLoanCols(), fn ($c) => $c['key'] !== 'name'))];
            $ss = $this->lendingDashSheet($x, $rows, null);
            $ss->getActiveSheet()->setTitle('All loans');
            // one sheet (PDF page) per loan: the same loan document as Print / PDF on a loan
            $co = $this->loanCompany($request);
            foreach (\App\Models\LendingLoan::with('member', 'schedules')->where('member_id', $memberId)->orderByDesc('id')->get() as $loan) {
                $one = $this->loanSheet($loan->toArray(), $co);
                $sh = $one->getActiveSheet();
                $sh->setTitle(mb_substr(preg_replace('/[^A-Za-z0-9 -]/', '', (string) $loan->reference_no) ?: "Loan {$loan->id}", 0, 31));
                $ss->addExternalSheet($sh);
            }
            $ss->setActiveSheetIndex(0);
            return $this->lendingSend($ss, 'BORROWER-' . preg_replace('/[^A-Za-z0-9]+/', '_', $m->name), $format);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface | \Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'Borrower print failed: ' . $e->getMessage()], 422);
        }
    }

    /** the loans as print rows (same columns as the Loans table) */
    private function lendingLoanRows(callable $where, string $sort, string $dir): array
    {
        $sorts = ['reference_no' => 'L.reference_no', 'member' => 'M.name', 'date_released' => 'L.date_released', 'interest' => 'L.interest_rate', 'term' => 'L.dues',
            'principal' => 'L.principal', 'total_payable' => 'L.total_payable', 'amount_per_due' => 'L.amount_per_due', 'total_paid' => 'L.total_paid',
            'balance' => 'L.balance', 'deduction_mode' => 'L.deduction_mode', 'status' => 'L.status'];
        $qb = \Illuminate\Support\Facades\DB::table('t_lending_loan as L')->leftJoin('m_lending_member as M', 'M.id', '=', 'L.member_id');
        $where($qb);
        if (isset($sorts[$sort])) $qb->orderBy($sorts[$sort], $dir === 'asc' ? 'asc' : 'desc');
        $qb->orderByDesc('L.id');
        $freq = ['semi_monthly' => 'every 15th / end', 'monthly' => 'monthly', 'weekly' => 'weekly'];
        $rate = ['per_day' => 'per day', 'per_month' => 'per month', 'fixed' => 'fixed', 'flat' => 'per due · flat'];
        return $qb->get(['L.*', 'M.name', 'M.code'])->map(function ($l) use ($freq, $rate) {
            $pct = rtrim(rtrim(number_format((float) $l->interest_rate * 100, 3), '0'), '.') . '%';
            return [
                'reference_no' => $l->reference_no, 'name' => $l->name, 'date_released' => $l->date_released,
                'interest' => $l->interest_type === 'fixed' ? number_format((float) $l->fixed_interest, 2) . ' fixed' : "{$pct} " . ($rate[$l->interest_type] ?? ''),
                'term' => $l->interest_type === 'flat' ? (($l->dues ?: $l->term_months) . ' dues · ' . ($freq[$l->due_frequency] ?? $l->due_frequency))
                    : ($l->term_months . ' mo · ' . ($freq[$l->due_frequency] ?? 'monthly')),
                'principal' => (float) $l->principal, 'total_payable' => (float) $l->total_payable, 'amount_per_due' => (float) $l->amount_per_due,
                'total_paid' => (float) $l->total_paid, 'balance' => (float) $l->balance,
                'pay_by' => $l->deduction_mode === 'payroll' ? 'Payroll' : 'Manual', 'status' => ucfirst((string) $l->status),
                // Collection (like the UTANG sheet)
                'no' => 0, 'date_requested' => $this->collectionRequested($l),
                'monthly_rate' => round((float) $l->interest_rate * $this->collectionPerMonth($l), 4),
                'period' => $this->collectionPeriod($l), 'total_interest' => (float) $l->total_interest,
                'first_due_date' => $l->first_due_date, 'maturity_date' => $l->maturity_date,
                'per_collection' => (float) $l->amount_per_due, 'one_pct' => round((float) $l->principal * 0.01, 2),
                'remarks' => trim((string) ($l->approver_remarks ?: $l->purpose ?: '')),
            ];
        })->all();
    }

    /** dues a month: every 15th / end 2 · weekly 4 · monthly 1 */
    private function collectionPerMonth($l): int
    {
        return ['semi_monthly' => 2, 'weekly' => 4][$l->due_frequency] ?? 1;
    }

    /** repayment period: months (weekly → weeks) */
    private function collectionPeriod($l): string
    {
        $n = (int) ($l->dues ?: $l->term_months);
        if ($l->due_frequency === 'weekly') return "{$n} wk";
        $m = $l->due_frequency === 'semi_monthly' ? $n / 2 : $n;
        return rtrim(rtrim(number_format($m, 1), '0'), '.');
    }

    /** date requested = the day the loan was made (an Excel load has no request day → the release day) */
    private function collectionRequested($l): ?string
    {
        $c = $l->created_at ? substr((string) $l->created_at, 0, 10) : null;
        return $l->date_released && (!$c || $c > $l->date_released) ? $l->date_released : $c;
    }

    private function lendingCollectionCols(): array
    {
        return [
            ['key' => 'no', 'label' => 'No', 'type' => 'int'], ['key' => 'reference_no', 'label' => 'Form #', 'type' => 'text'],
            ['key' => 'date_requested', 'label' => 'Date requested', 'type' => 'date'], ['key' => 'name', 'label' => "Borrower's name", 'type' => 'text'],
            ['key' => 'status', 'label' => 'Status', 'type' => 'text'], ['key' => 'date_released', 'label' => 'Date of release', 'type' => 'date'],
            ['key' => 'principal', 'label' => 'Amount', 'type' => 'money'], ['key' => 'monthly_rate', 'label' => 'Interest (monthly)', 'type' => 'text'],
            ['key' => 'period', 'label' => 'Repayment period', 'type' => 'text'], ['key' => 'total_interest', 'label' => 'Interest', 'type' => 'money'],
            ['key' => 'total_payable', 'label' => 'Total amount', 'type' => 'money'], ['key' => 'first_due_date', 'label' => 'Start date', 'type' => 'date'],
            ['key' => 'maturity_date', 'label' => 'End date', 'type' => 'date'], ['key' => 'per_collection', 'label' => 'Per collection', 'type' => 'money'],
            ['key' => 'one_pct', 'label' => 'One (1)% PR', 'type' => 'money'], ['key' => 'remarks', 'label' => 'Remarks', 'type' => 'text'],
        ];
    }

    private function lendingLoanCols(): array
    {
        return [
            ['key' => 'reference_no', 'label' => 'Loan #', 'type' => 'text'], ['key' => 'name', 'label' => 'Borrower', 'type' => 'text'],
            ['key' => 'date_released', 'label' => 'Released', 'type' => 'date'], ['key' => 'interest', 'label' => 'Interest', 'type' => 'text'],
            ['key' => 'term', 'label' => 'Term', 'type' => 'text'], ['key' => 'principal', 'label' => 'Principal', 'type' => 'money'],
            ['key' => 'total_payable', 'label' => 'Payable', 'type' => 'money'], ['key' => 'amount_per_due', 'label' => 'Per due', 'type' => 'money'],
            ['key' => 'total_paid', 'label' => 'Paid', 'type' => 'money'], ['key' => 'balance', 'label' => 'Balance', 'type' => 'money'],
            ['key' => 'pay_by', 'label' => 'Pay by', 'type' => 'text'], ['key' => 'status', 'label' => 'Status', 'type' => 'text'],
        ];
    }

    /** PDF (inline) or Excel download of a spreadsheet */
    private function lendingSend(Spreadsheet $ss, string $base, string $format)
    {
        if ($format === 'xlsx') {
            $xlsx = $this->tempFile('xlsx');
            (new Xlsx($ss))->save($xlsx);
            return response()->download($xlsx, "{$base}.xlsx", ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend(true);
        }
        $pdf = $this->poToPdf($ss);
        return response()->download($pdf, "{$base}.pdf", ['Content-Type' => 'application/pdf'], 'inline')->deleteFileAfterSend(true);
    }

    /* ======================= Lending → Reports =======================
       GET /api/print/lending-report/{report}?from=&to=&q=&account=&format=pdf|xlsx   report = income-statement | journal | ledger */
    public function lendingReportPrint(Request $request, string $report)
    {
        abort_unless(in_array($report, ['income-statement', 'journal', 'ledger'], true), 404);
        $format = $request->query('format') === 'xlsx' ? 'xlsx' : 'pdf';
        try {
            $hr = app(\App\Http\Controllers\Api\HRManagmentController::class);
            $req = Request::create('/', 'GET', $request->only(['from', 'to', 'q', 'account']));
            $fmt = fn ($d) => \Carbon\Carbon::parse($d)->format('M d, Y');
            if ($report === 'income-statement') {
                $d = $hr->lendingIncomeStatement($req)->getData(true);
                // income (+) · expenses (−) · = net income
                $formula = array_merge(
                    array_map(fn ($l) => ['label' => "{$l['account']} · {$l['name']}", 'key' => null, 'amount' => $l['amount'], 'op' => '+'], $d['income']),
                    array_map(fn ($l) => ['label' => "{$l['account']} · {$l['name']}", 'key' => null, 'amount' => $l['amount'], 'op' => '−'], $d['expenses']),
                );
                $x = ['title' => 'Income Statement · ' . $fmt($d['from']) . ' – ' . $fmt($d['to']), 'as_of' => $d['to'], 'columns' => [], 'rows' => [],
                    'formula' => $formula, 'title_total' => 'Net income'];
                $base = "INCOME-STATEMENT-{$d['from']}-{$d['to']}";
            } elseif ($report === 'journal') {
                $d = $hr->lendingJournal($req)->getData(true);
                $rows = array_map(fn ($r) => $r['first'] ? $r : array_merge($r, ['date' => null, 'ref' => '', 'type' => '']), $d['rows']);
                $x = ['title' => 'Journal · ' . $fmt($d['from']) . ' – ' . $fmt($d['to']), 'as_of' => $d['to'], 'formula' => [], 'rows' => $rows, 'columns' => [
                    ['key' => 'date', 'label' => 'Date', 'type' => 'date'], ['key' => 'ref', 'label' => 'Ref #', 'type' => 'text'], ['key' => 'type', 'label' => 'Type', 'type' => 'text'],
                    ['key' => 'description', 'label' => 'Description', 'type' => 'text'], ['key' => 'account', 'label' => 'Acct', 'type' => 'text'],
                    ['key' => 'account_name', 'label' => 'Account', 'type' => 'text'], ['key' => 'debit', 'label' => 'Debit', 'type' => 'money'], ['key' => 'credit', 'label' => 'Credit', 'type' => 'money'],
                ]];
                $base = "JOURNAL-{$d['from']}-{$d['to']}";
            } else {
                $d = $hr->lendingLedger($req)->getData(true);
                $rows = array_merge([['date' => $d['from'], 'ref' => '', 'type' => '', 'description' => 'Opening balance', 'debit' => 0, 'credit' => 0, 'balance' => $d['opening']]], $d['rows']);
                $x = ['title' => "Ledger · {$d['account']} {$d['account_name']} · " . $fmt($d['from']) . ' – ' . $fmt($d['to']), 'as_of' => $d['to'],
                    'formula' => [['label' => 'Opening balance', 'key' => null, 'amount' => $d['opening'], 'op' => '+'],
                        ['label' => 'Debits', 'key' => null, 'amount' => $d['total_debit'], 'op' => $d['normal'] === 'D' ? '+' : '−'],
                        ['label' => 'Credits', 'key' => null, 'amount' => $d['total_credit'], 'op' => $d['normal'] === 'D' ? '−' : '+']],
                    'title_total' => 'Closing balance', 'rows' => $rows, 'columns' => [
                        ['key' => 'date', 'label' => 'Date', 'type' => 'date'], ['key' => 'ref', 'label' => 'Ref #', 'type' => 'text'], ['key' => 'type', 'label' => 'Type', 'type' => 'text'],
                        ['key' => 'description', 'label' => 'Description', 'type' => 'text'], ['key' => 'debit', 'label' => 'Debit', 'type' => 'money'],
                        ['key' => 'credit', 'label' => 'Credit', 'type' => 'money'], ['key' => 'balance', 'label' => 'Balance', 'type' => 'bal'],
                    ]];
                $base = "LEDGER-{$d['account']}-{$d['from']}-{$d['to']}";
            }
            return $this->lendingSend($this->lendingDashSheet($x, $x['rows'], $request->query('q') ?: null), $base, $format);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface | \Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'Report print failed: ' . $e->getMessage()], 422);
        }
    }

    /* ======================= Lending → Collection (Acknowledgement Report) =======================
       GET /api/print/lending-collection?from=&to=&q=&sort=&dir=&format=pdf|xlsx
       NO · DATE · AR NO · LOAN NO. · NAME · PAYMENT # · PRINCIPAL · INTEREST · AMOUNT (same rows as the Collection tab) */
    public function lendingCollectionPrint(Request $request)
    {
        $format = $request->query('format') === 'xlsx' ? 'xlsx' : 'pdf';
        try {
            // straight from the loan PAYMENTS (t_lending_loan_payment): one row per payment, date order
            //   a payment saved without its principal / interest split → interest first (up to the due's interest), the rest principal
            $from = $request->query('from');
            $to = $request->query('to');
            $q = trim((string) $request->query('q', ''));
            $pays = \Illuminate\Support\Facades\DB::table('t_lending_loan_payment as P')
                ->join('t_lending_loan as L', 'L.id', '=', 'P.loan_id')
                ->leftJoin('m_lending_member as M', 'M.id', '=', 'L.member_id')
                ->leftJoin('t_lending_loan_schedule as S', 'S.id', '=', 'P.schedule_id')
                ->whereIn('L.status', ['released', 'paid'])
                ->when($from, fn ($w) => $w->whereDate('P.payment_date', '>=', $from))
                ->when($to, fn ($w) => $w->whereDate('P.payment_date', '<=', $to))
                ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('L.reference_no', 'like', "%{$q}%")->orWhere('M.name', 'like', "%{$q}%")
                    ->orWhere('M.code', 'like', "%{$q}%")->orWhere('P.or_number', 'like', "%{$q}%")))
                ->orderBy('P.payment_date')->orderBy('P.id')
                ->get(['P.payment_date', 'P.or_number', 'P.amount', 'P.principal_paid', 'P.interest_paid', 'P.penalty_paid', 'L.reference_no', 'M.name', 'S.due_no', 'S.interest_due']);
            $rows = [];
            foreach ($pays as $i => $p) {
                $amt = round((float) $p->amount, 2);
                $prin = round((float) $p->principal_paid, 2);
                $pen = round((float) ($p->penalty_paid ?? 0), 2);
                $int = round($amt - $prin - $pen, 2);                                   // same as the Ledger: the rest after principal and penalty
                if ($prin == 0.0 && (float) $p->interest_paid == 0.0 && $amt > 0) {
                    $int = round(min($amt, (float) ($p->interest_due ?? 0)), 2);
                    $prin = round($amt - $int, 2);
                    $pen = 0.0;
                }
                $rows[] = ['no' => (string) ($i + 1), 'date' => $p->payment_date, 'ar_no' => (string) ($p->or_number ?? ''), 'loan_no' => $p->reference_no,
                    'name' => $p->name, 'payment_no' => $p->due_no !== null ? (string) $p->due_no : '', 'principal' => $prin, 'interest' => $int, 'penalty' => $pen, 'amount' => $amt];
            }
            $fmt = fn ($v) => \Carbon\Carbon::parse($v)->format('M d, Y');
            $period = ($request->query('from') ? $fmt($request->query('from')) : 'Start') . ' – ' . ($request->query('to') ? $fmt($request->query('to')) : 'today');
            $x = ['title' => "Acknowledgement Report · {$period}" . ($request->query('q') ? ' · ' . $request->query('q') : ''),
                'as_of' => \App\Services\LendingCalculator::today(), 'formula' => [], 'rows' => $rows, 'columns' => [
                    ['key' => 'no', 'label' => 'No', 'type' => 'text'], ['key' => 'date', 'label' => 'Date', 'type' => 'date'], ['key' => 'ar_no', 'label' => 'AR No', 'type' => 'text'],
                    ['key' => 'loan_no', 'label' => 'Loan No.', 'type' => 'text'], ['key' => 'name', 'label' => 'Name', 'type' => 'text'],
                    ['key' => 'payment_no', 'label' => 'Payment #', 'type' => 'text'], ['key' => 'principal', 'label' => 'Principal', 'type' => 'money'],
                    ['key' => 'interest', 'label' => 'Interest', 'type' => 'money'], ['key' => 'penalty', 'label' => 'Penalty', 'type' => 'money'], ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
                ]];
            $base = 'COLLECTION-' . ($request->query('from') ?: 'start') . '-' . ($request->query('to') ?: 'today');
            return $this->lendingSend($this->lendingDashSheet($x, $rows, null), $base, $format);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface | \Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'Collection print failed: ' . $e->getMessage()], 422);
        }
    }
}