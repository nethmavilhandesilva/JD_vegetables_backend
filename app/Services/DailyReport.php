<?php

namespace App\Services;

use App\Http\Controllers\AccountsController;
use App\Http\Controllers\ManualLoanController;
use App\Mail\DailyBusinessReportMail;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

/**
 * The owner's daily business report: collects the figures of one day (and what they are compared
 * with) and emails them. Amounts follow the screens:
 *  - sales:  customer bill amount (weight x price + bag price + kuliya), as Total Sales on Billing
 *  - profit: the profit saved with each record (sale amount - supplier amount = commission)
 *  - money owed: Accounts > Customers
 * A section whose table is missing is left out and named in `skipped`; it never stops the report.
 */
class DailyReport
{
    private array $skipped = [];

    /**
     * @param string $date   the day reported
     * @param bool   $dayEnd true while processing the day: every record still in `sales` belongs to it
     * @param string|null $asOf cheques are due / overdue compared with this day
     */
    public function build(string $date, bool $dayEnd = false, ?string $asOf = null): array
    {
        $this->skipped = [];
        $asOf = max($date, $asOf ?? $date);
        $lines = $this->lines($date, $dayEnd);
        $history = $this->dailyTotals($date);
        $today = $this->sumUp($lines);
        $previous = $history->last();
        $previousLines = $previous ? $this->lines($previous['date'], false) : collect();

        $r = [
            'date' => $date,
            'as_of' => $asOf,
            'lines' => $lines,
            'totals' => $today,
            'previous' => $previous,
            'average' => $this->average($history),
            'trend' => $history->take(-13)->push(['date' => $date, 'sales' => $today['sales'], 'profit' => $today['profit'], 'weight' => $today['weight']])->values()->all(),
            'month' => $this->monthSoFar($date, $today),
            'items' => $this->items($lines, $previousLines),
            'customers' => $this->customers($lines),
            'suppliers' => $this->section('Suppliers', fn () => $this->suppliers($lines), []),
            'bills' => $this->bills($lines),
            'missing_customers' => $this->section('Regular customers', fn () => $this->missingCustomers($date, $lines, $history), []),
            'debt' => $this->section('Money owed by customers', fn () => $this->debt($date)),
            'received' => $this->section('Payments received', fn () => $this->received($date)),
            'cheques' => $this->section('Cheques', fn () => $this->cheques($asOf)),
            'stock' => $this->section('Stock', fn () => $this->stock($date, $lines)),
            'workers' => $this->section('Bag cost workers', fn () => $this->workers($date)),
            'corrections' => $this->section('Corrections', fn () => $this->corrections($date)),
            'loans' => $this->section('Loans, income and expenses', fn () => $this->loans($date)),
            'supplier_loans' => $this->section('Supplier loans', fn () => $this->supplierLoans()),
            'new_bills' => $this->section('New Bills', fn () => $this->newBills($date, $dayEnd)),
        ];
        $r['skipped'] = $this->skipped;
        $r['actions'] = $this->actions($r);
        $r['insights'] = $this->insights($r);
        return $r;
    }

    public function isEmpty(array $r): bool
    {
        return $r['lines']->isEmpty() && empty($r['new_bills']['rows']) && empty($r['received']['rows']) && empty($r['loans']['rows']);
    }

    /** Sends the report. Returns null when it was handed to the mail server, otherwise the reason. */
    public function send(array $report): ?string
    {
        $to = config('reports.daily_recipients');
        if (!$to) {
            return 'No email address is set for the daily report.';
        }
        $mailer = config('mail.default');
        if (in_array(config("mail.mailers.{$mailer}.transport"), ['log', null], true)) {
            return "Email is not set up on the server (MAIL_MAILER is '{$mailer}').";
        }
        @set_time_limit(180); // a slow mail server must not cut the request off
        try {
            Mail::to($to)->send(new DailyBusinessReportMail($report));
            return null;
        } catch (\Throwable $e) {
            Log::error('Daily report email failed: ' . $e->getMessage());
            return mb_strimwidth($e->getMessage(), 0, 200, '...');
        }
    }

    /** The day the records in `sales` belong to: the date most of them carry, otherwise the working date. */
    public function salesDay(): string
    {
        $day = substr((string) DB::table('sales')->whereNotNull('Date')->selectRaw('substr(`Date`, 1, 10) AS d, COUNT(*) AS n')
            ->groupBy('d')->orderByDesc('n')->orderByDesc('d')->value('d'), 0, 10);
        if ($this->isDate($day)) {
            return $day;
        }
        $working = substr((string) Setting::value('value'), 0, 10);
        return $this->isDate($working) ? $working : now(config('reports.timezone'))->toDateString();
    }

    // ---------- reading the sales ----------

    /** Every sale record of the day, from today's sales and from the sales history. */
    private function lines(string $date, bool $wholeSalesTable): Collection
    {
        $next = Carbon::parse($date)->addDay()->toDateString();
        $rows = collect();
        foreach (['sales', 'sales_histories'] as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            $q = DB::table($table);
            if ($table !== 'sales' || !$wholeSalesTable) {
                $q->where('Date', '>=', $date)->where('Date', '<', $next);
            }
            $rows = $rows->concat($q->orderBy('id')->get());
        }
        return $rows->map(function ($s) {
            $name = trim((string) ($s->item_name ?? '')) ?: (string) ($s->item_code ?? '-');
            $weight = (float) $s->weight;
            $packs = (float) $s->packs;
            $kuliya = stripos($name, 'box') !== false ? 0.0 : (float) ($s->Kuliya ?? 0);
            $bagPrice = (float) ($s->CustomerPackCost ?? 0);
            return [
                'bill_no' => trim((string) ($s->bill_no ?? '')),
                'printed' => ($s->bill_printed ?? '') === 'Y',
                'customer' => strtoupper(trim((string) $s->customer_code)) ?: '-',
                'supplier' => strtoupper(trim((string) ($s->supplier_code ?? ''))) ?: '-',
                'supplier_bill_no' => trim((string) ($s->supplier_bill_no ?? '')),
                'item_code' => (string) $s->item_code,
                'item' => $name,
                'weight' => $weight,
                'packs' => $packs,
                'price' => (float) $s->price_per_kg,
                'sales' => $weight * (float) $s->price_per_kg + $packs * $bagPrice + $kuliya,
                'kuliya' => $kuliya,
                'supplier_weight' => (float) ($s->SupplierWeight ?? $s->weight),
                'supplier_price' => (float) ($s->SupplierPricePerKg ?? 0),
                'supplier_total' => (float) ($s->SupplierTotal ?? 0),
                'bag_cost' => $kuliya + $bagPrice, // added on the supplier bill
                'profit' => (float) ($s->profit ?? 0),
                'cash' => ($s->credit_transaction ?? '') === 'N',
            ];
        })->values();
    }

    private function sumUp(Collection $lines): array
    {
        $sales = $lines->sum('sales');
        $cash = $lines->where('cash', true)->sum('sales');
        $goods = $lines->sum(fn ($l) => $l['weight'] * $l['price']);
        $unprinted = $lines->where('printed', false);
        return [
            'sales' => round($sales, 2),
            'profit' => round($lines->sum('profit'), 2),
            'margin' => $goods > 0 ? $lines->sum('profit') / $goods * 100 : 0.0,
            'weight' => round($lines->sum('weight'), 2),
            'packs' => $lines->sum('packs'),
            'kuliya' => round($lines->sum('kuliya'), 2),
            'cash' => round($cash, 2),
            'credit' => round($sales - $cash, 2),
            'bills' => $lines->where('bill_no', '<>', '')->unique(fn ($l) => $l['customer'] . '|' . $l['bill_no'])->count(),
            'customers' => $lines->unique('customer')->count(),
            'suppliers' => $lines->unique('supplier')->count(),
            'records' => $lines->count(),
            'unprinted' => ['records' => $unprinted->count(), 'customers' => $unprinted->unique('customer')->count(), 'amount' => round($unprinted->sum('sales'), 2)],
        ];
    }

    /** Totals of each earlier trading day (last 45 days), oldest first. */
    private function dailyTotals(string $date): Collection
    {
        return $this->totalsBetween(Carbon::parse($date)->subDays(45)->toDateString(), $date);
    }

    /** Daily totals of the sales history, $from included and $before not. */
    private function totalsBetween(string $from, string $before): Collection
    {
        if (!Schema::hasTable('sales_histories')) {
            return collect();
        }
        $cols = array_map('strtolower', Schema::getColumnListing('sales_histories'));
        $col = fn ($c) => in_array(strtolower($c), $cols, true) ? "COALESCE(`{$c}`,0)" : '0';
        return DB::table('sales_histories')->where('Date', '>=', $from)->where('Date', '<', $before)
            ->selectRaw('substr(`Date`, 1, 10) AS d, SUM(COALESCE(weight,0)) AS weight, SUM(' . $col('profit') . ') AS profit')
            ->selectRaw('SUM(COALESCE(weight,0) * COALESCE(price_per_kg,0) + COALESCE(packs,0) * ' . $col('CustomerPackCost')
                . " + CASE WHEN UPPER(COALESCE(item_name,'')) LIKE '%BOX%' THEN 0 ELSE " . $col('Kuliya') . ' END) AS sales')
            ->groupBy('d')->orderBy('d')->get()
            ->map(fn ($d) => ['date' => $d->d, 'sales' => round((float) $d->sales, 2), 'profit' => round((float) $d->profit, 2), 'weight' => (float) $d->weight])
            ->values();
    }

    /** Average of the last 7 trading days (needs at least 3). */
    private function average(Collection $history): ?array
    {
        $week = $history->take(-7);
        return $week->count() < 3 ? null : ['days' => $week->count(), 'sales' => $week->avg('sales'), 'profit' => $week->avg('profit')];
    }

    /** This month up to the day, against the same days of last month. */
    private function monthSoFar(string $date, array $today): array
    {
        $day = Carbon::parse($date);
        $start = $day->copy()->startOfMonth();
        $now = $this->totalsBetween($start->toDateString(), $date);
        $lastStart = $start->copy()->subMonth();
        $lastEnd = $lastStart->copy()->addDays(min($day->day, $lastStart->daysInMonth));
        $last = $this->totalsBetween($lastStart->toDateString(), $lastEnd->toDateString());
        return [
            'name' => $day->format('F'),
            'last_name' => $lastStart->format('F'),
            'sales' => $now->sum('sales') + $today['sales'],
            'profit' => $now->sum('profit') + $today['profit'],
            'days' => $now->count() + ($today['records'] ? 1 : 0),
            // Compared only when last month was recorded from its start
            'last' => $last->count() >= 3 && $last->first()['date'] <= $lastStart->copy()->addDays(4)->toDateString()
                ? ['sales' => $last->sum('sales'), 'profit' => $last->sum('profit'), 'days' => $last->count()] : null,
        ];
    }

    // ---------- the day, grouped ----------

    private function items(Collection $lines, Collection $previousLines): array
    {
        $avg = fn (Collection $g) => $g->sum('weight') > 0 ? $g->sum(fn ($l) => $l['weight'] * $l['price']) / $g->sum('weight') : 0.0;
        $before = $previousLines->groupBy('item_code')->map($avg);
        return $lines->groupBy('item_code')->map(function ($g, $code) use ($avg, $before) {
            $price = $avg($g);
            $goods = $g->sum(fn ($l) => $l['weight'] * $l['price']);
            $was = $before[$code] ?? 0.0;
            $prices = $g->pluck('price')->filter(fn ($p) => $p > 0);
            return [
                'code' => (string) $code, 'item' => $g->first()['item'], 'weight' => $g->sum('weight'), 'packs' => $g->sum('packs'),
                'price' => $price, 'min_price' => (float) $prices->min(), 'max_price' => (float) $prices->max(),
                'price_before' => $was > 0 ? $was : null, 'price_change' => $was > 0 && $price > 0 ? ($price - $was) / $was * 100 : null,
                'sales' => $g->sum('sales'), 'profit' => $g->sum('profit'), 'margin' => $goods > 0 ? $g->sum('profit') / $goods * 100 : 0.0,
            ];
        })->sortByDesc('sales')->values()->all();
    }

    private function customers(Collection $lines): array
    {
        return $lines->groupBy('customer')->map(fn ($g, $code) => [
            'customer' => (string) $code, 'bills' => $g->where('bill_no', '<>', '')->unique('bill_no')->count(),
            'weight' => $g->sum('weight'), 'packs' => $g->sum('packs'), 'sales' => $g->sum('sales'),
            'cash' => $g->where('cash', true)->sum('sales'), 'profit' => $g->sum('profit'),
        ])->sortByDesc('sales')->values()->all();
    }

    private function bills(Collection $lines): array
    {
        return $lines->groupBy(fn ($l) => $l['customer'] . '|' . $l['bill_no'])->map(fn ($g) => [
            'bill_no' => $g->first()['bill_no'] ?: 'Not printed', 'customer' => $g->first()['customer'], 'records' => $g->count(),
            'weight' => $g->sum('weight'), 'packs' => $g->sum('packs'), 'sales' => $g->sum('sales'),
            'type' => $g->every(fn ($l) => $l['cash']) ? 'Cash' : 'Credit', 'profit' => $g->sum('profit'),
        ])->sortBy(fn ($b) => is_numeric($b['bill_no']) ? (int) $b['bill_no'] : PHP_INT_MAX)->values()->all();
    }

    /** What is payable to each supplier for the day, as on the supplier bill. */
    private function suppliers(Collection $lines): array
    {
        $charges = [];
        $numbers = $lines->pluck('supplier_bill_no')->filter()->unique()->values();
        if ($numbers->isNotEmpty() && Schema::hasTable('supplier_bill_links')) {
            foreach (DB::table('supplier_bill_links')->whereIn('bill_no', $numbers)->orderBy('id')->get() as $l) {
                $charges[(string) $l->bill_no] = [(float) ($l->advance_amount ?? 0), (float) ($l->hire_amount ?? 0)];
            }
        }
        $pending = DB::table('suppliers')->get()
            ->mapWithKeys(fn ($s) => [strtoupper(trim((string) $s->code)) => [(float) ($s->advance_amount ?? 0), (float) ($s->hire_amount ?? 0)]]);

        return $lines->groupBy('supplier')->map(function ($g, $code) use ($charges, $pending) {
            $advance = $hire = 0.0;
            foreach ($g->pluck('supplier_bill_no')->unique() as $no) {
                // No bill yet: the advance / hire still waiting on the supplier
                [$a, $h] = $no !== '' ? ($charges[$no] ?? [0.0, 0.0]) : ($pending[$code] ?? [0.0, 0.0]);
                $advance += $a;
                $hire += $h;
            }
            $total = $g->sum('supplier_total');
            $bags = $g->sum('bag_cost');
            return [
                'supplier' => (string) $code, 'weight' => $g->sum('supplier_weight'), 'packs' => $g->sum('packs'), 'total' => $total, 'bag_cost' => $bags,
                'advance' => $advance, 'hire' => $hire, 'net' => $total + $bags - $advance - $hire, 'profit' => $g->sum('profit'),
                'unprinted' => $g->where('supplier_bill_no', '')->count(),
            ];
        })->sortByDesc('total')->values()->all();
    }

    /** Customers who bought on at least 5 of the last 7 trading days, but not today. */
    private function missingCustomers(string $date, Collection $lines, Collection $history): array
    {
        $days = $history->take(-7)->pluck('date');
        if ($days->count() < 7 || $lines->isEmpty()) {
            return [];
        }
        $here = $lines->pluck('customer')->flip();
        return DB::table('sales_histories')->where('Date', '>=', $days->first())->where('Date', '<', $date)
            ->selectRaw('UPPER(TRIM(customer_code)) AS c, COUNT(DISTINCT substr(`Date`, 1, 10)) AS days, SUM(total) AS total')
            ->groupBy('c')->get()
            ->filter(fn ($c) => $c->c !== '' && $c->days >= 5 && !$here->has($c->c))
            ->map(fn ($c) => ['customer' => (string) $c->c, 'days' => (int) $c->days, 'per_day' => (float) $c->total / $c->days])
            ->sortByDesc('per_day')->values()->all();
    }

    // ---------- money ----------

    /** Open customer balances, as Accounts > Customers, with how old they are. */
    private function debt(string $date): array
    {
        $month = substr($date, 0, 7);
        $age = ['this' => 0.0, 'last' => 0.0, 'older' => 0.0];
        $lastMonth = Carbon::parse($month . '-01')->subMonth()->format('Y-m');
        $rows = [];
        foreach (app(AccountsController::class)->customers()->getData(true)['customers'] as $c) {
            $balance = (float) ($c['credit']['balance'] ?? 0);
            if ($balance <= 0.009) {
                continue;
            }
            $oldest = null;
            foreach ($c['months'] as $m) {
                $open = (float) ($m['credit']['balance'] ?? 0);
                if ($open <= 0.009) {
                    continue;
                }
                $oldest = $oldest ?? $m['month'];
                $age[$m['month'] === '' || $m['month'] >= $month ? 'this' : ($m['month'] === $lastMonth ? 'last' : 'older')] += $open;
            }
            $rows[] = ['customer' => $c['customer_code'], 'name' => $c['full_name'], 'bills' => $c['credit']['bills'], 'balance' => $balance,
                'since' => $oldest ?: null, 'last_sale' => $c['credit']['last_date']];
        }
        usort($rows, fn ($a, $b) => $b['balance'] <=> $a['balance']);
        return ['total' => array_sum(array_column($rows, 'balance')), 'age' => $age, 'rows' => $rows];
    }

    /** Payments typed in Accounts > Customers on the day (not the ones taken from an earlier payment). */
    private function received(string $date): array
    {
        $rows = DB::table('customer_bill_settlements')->where('received_date', '>=', $date)
            ->where('received_date', '<', Carbon::parse($date)->addDay()->toDateString())->where('amount', '>', 0)->orderBy('id')->get()
            ->filter(fn ($r) => !($r->from_credit ?? false))
            ->map(fn ($r) => ['customer' => strtoupper(trim((string) $r->customer_code)), 'bill_no' => (string) $r->bill_no, 'amount' => (float) $r->amount, 'note' => (string) $r->note])->values()->all();
        return ['total' => array_sum(array_column($rows, 'amount')), 'rows' => $rows];
    }

    /** waiting: no status chosen yet; returned: came back from the bank. */
    private function cheques(string $asOf): array
    {
        $week = Carbon::parse($asOf)->addDays(7)->toDateString();
        $all = DB::table('customer_cheques')->orderBy('cheque_date')->orderBy('id')->get()->map(function ($c) use ($asOf, $week) {
            $date = substr((string) $c->cheque_date, 0, 10);
            $status = (string) ($c->payment_option ?? '');
            return ['customer' => strtoupper(trim((string) $c->customer_code)), 'date' => $date, 'received' => substr((string) $c->received_date, 0, 10),
                'amount' => (float) $c->amount, 'status' => $status, 'given_to' => (string) ($c->given_to ?? ''),
                'group' => $status === 'returned' ? 'returned' : ($status !== '' ? 'done' : ($date <= $asOf ? 'due' : ($date <= $week ? 'soon' : 'later')))];
        });
        $sum = fn ($g) => ['count' => $all->where('group', $g)->count(), 'amount' => $all->where('group', $g)->sum('amount')];
        return ['due' => $sum('due'), 'soon' => $sum('soon'), 'later' => $sum('later'), 'returned' => $sum('returned'), 'rows' => $all->values()->all()];
    }

    /** Give / Take Loans and Income / Expenses typed on the day. */
    private function loans(string $date): array
    {
        $q = DB::table('income_expenses');
        $next = Carbon::parse($date)->addDay()->toDateString();
        if (Schema::hasColumn('income_expenses', 'Date')) {
            $q->where('Date', '>=', $date)->where('Date', '<', $next);
        } else {
            $q->where('created_at', '>=', $date)->where('created_at', '<', $next);
        }
        $kinds = [
            'old' => ['Customer paid back a loan', 'in'], 'farmer_old' => ['Farmer paid back a loan', 'in'], 'ingoing' => ['Income', 'in'],
            'today' => ['Loan given to a customer', 'out'], 'farmer_today' => ['Loan given to a farmer', 'out'], 'outgoing' => ['Expense', 'out'],
        ];
        $rows = $q->orderBy('id')->get()->filter(fn ($r) => isset($kinds[$r->loan_type]) && ($r->status ?? '') !== 'return')
            ->map(fn ($r) => ['kind' => $kinds[$r->loan_type][0], 'way' => $kinds[$r->loan_type][1], 'expense' => $r->loan_type === 'outgoing',
                'who' => strtoupper(trim((string) (($r->customer_short_name ?? '') ?: ($r->supplier_code ?? '')))),
                'description' => (string) ($r->description ?? ''), 'amount' => abs((float) $r->amount)])->values();
        return ['in' => $rows->where('way', 'in')->sum('amount'), 'out' => $rows->where('way', 'out')->sum('amount'),
            'expenses' => $rows->where('expense', true)->sum('amount'), 'rows' => $rows->all()];
    }

    /** Supplier Loans page: what suppliers still owe. */
    private function supplierLoans(): array
    {
        $rows = collect(app(ManualLoanController::class)->supplierLoans()->getData(true)['loans'])->where('balance', '>', 0.009)
            ->map(fn ($l) => ['supplier' => (string) $l['code'], 'date' => $l['date'], 'bill_no' => (string) $l['bill_no'], 'amount' => (float) $l['amount'], 'received' => (float) $l['received'], 'balance' => (float) $l['balance']])
            ->sortByDesc('balance')->values()->all();
        return ['total' => array_sum(array_column($rows, 'balance')), 'rows' => $rows];
    }

    // ---------- other pages ----------

    /** Stock Management of the day: bought packs typed there, against the packs sold. */
    private function stock(string $date, Collection $lines): array
    {
        $saved = DB::table('stock_balances')->where('period_from', $date)->where('period_to', $date)->get();
        $sold = $lines->groupBy(fn ($l) => $l['supplier'] . '|' . $l['item_code']);
        $names = Schema::hasTable('items') ? DB::table('items')->pluck('type', 'no') : collect();
        $rows = $saved->filter(fn ($s) => $s->bought_packs !== null)->map(function ($s) use ($sold, $names) {
            $g = $sold[strtoupper(trim((string) $s->supplier_code)) . '|' . $s->item_code] ?? collect();
            return ['supplier' => strtoupper(trim((string) $s->supplier_code)), 'item' => (string) ($g->first()['item'] ?? $names[$s->item_code] ?? $s->item_code),
                'bought' => (float) $s->bought_packs, 'sold' => (float) $g->sum('packs'), 'sold_kg' => (float) $g->sum('weight'),
                'left' => round((float) $s->bought_packs - $g->sum('packs'), 2), 'note' => trim((string) $s->description)];
        })->sortByDesc('left')->values();
        return ['rows' => $rows->all(), 'left' => $rows->where('left', '>', 0)->sum('left'), 'over' => abs($rows->where('left', '<', 0)->sum('left')),
            'no_note' => $rows->filter(fn ($r) => $r['left'] > 0 && $r['note'] === '')->count(), 'entered' => $rows->count(), 'sold_lines' => $sold->count()];
    }

    private function workers(string $date): array
    {
        $rows = DB::table('kuliya_workers')->where('work_date', $date)->orderBy('sort_order')->get(['name', 'salary'])
            ->map(fn ($w) => ['name' => (string) $w->name, 'salary' => (float) $w->salary])->all();
        return ['total' => array_sum(array_column($rows, 'salary')), 'rows' => $rows];
    }

    /** Bills changed or deleted after they were made. */
    private function corrections(string $date): array
    {
        $rows = DB::table('salesadjustments')->where('Date', '>=', $date)->where('Date', '<', Carbon::parse($date)->addDay()->toDateString())->orderBy('id')->get()
            ->map(fn ($a) => ['type' => strtolower((string) $a->type), 'bill_no' => (string) $a->bill_no, 'customer' => strtoupper(trim((string) $a->customer_code)),
                'item' => (string) $a->item_name, 'weight' => (float) $a->weight, 'price' => (float) $a->price_per_kg, 'packs' => (float) $a->packs, 'total' => (float) $a->total]);
        $deleted = $rows->filter(fn ($a) => str_contains($a['type'], 'delet'));
        return ['edited' => $rows->where('type', 'updated')->count(),
            'deleted' => $deleted->count(), 'deleted_amount' => $deleted->sum('total'), 'rows' => $rows->all()];
    }

    /** Bills made on the New Bills page (they are not part of the sales above). */
    private function newBills(string $date, bool $dayEnd): array
    {
        $rows = collect();
        foreach (['new_supplier_bills', 'history_new_supplier_bills'] as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            $q = DB::table($table);
            if ($table !== 'new_supplier_bills' || !$dayEnd) {
                $q->where('bill_date', '>=', $date)->where('bill_date', '<', Carbon::parse($date)->addDay()->toDateString());
            }
            $rows = $rows->concat($q->orderBy('id')->get()->map(fn ($b) => [
                'bill_no' => (string) ($b->bill_no ?: 'Held'), 'kind' => ($b->bill_type ?? '') === 'customer' ? 'Customer' : 'Supplier',
                'code' => strtoupper(trim((string) $b->supplier_code)), 'packs' => (float) $b->total_packs, 'weight' => (float) $b->total_weight,
                'gross' => (float) $b->gross_amount, 'commission' => (float) ($b->commission_amount ?? 0), 'net' => (float) $b->net_amount, 'paid' => (float) $b->paid_amount,
            ]));
        }
        return ['rows' => $rows->values()->all(), 'customer' => $rows->where('kind', 'Customer')->sum('net'), 'supplier' => $rows->where('kind', 'Supplier')->sum('net'), 'commission' => $rows->sum('commission')];
    }

    // ---------- what it means ----------

    /** Things to do, most urgent first: [icon, title, text]. */
    private function actions(array $r): array
    {
        $out = [];
        $c = $r['cheques'];
        if ($c && $c['returned']['count']) {
            $who = collect($c['rows'])->where('group', 'returned')->pluck('customer')->unique()->take(4)->implode(', ');
            $out[] = ['bad', 'Collect ' . $this->count($c['returned']['count'], 'returned cheque') . ': ' . $this->rs($c['returned']['amount']), "The bank sent these back. Call {$who} for cash."];
        }
        if ($c && $c['due']['count']) {
            $out[] = ['bad', 'Bank ' . $this->count($c['due']['count'], 'cheque') . ' now: ' . $this->rs($c['due']['amount']), 'The cheque date has come and no status is chosen yet.'];
        }
        if ($r['debt'] && $r['debt']['age']['older'] > 0) {
            $before = Carbon::parse($r['date'])->startOfMonth()->subMonth()->format('Y-m');
            $old = collect($r['debt']['rows'])->filter(fn ($d) => $d['since'] && $d['since'] < $before)->take(3)->map(fn ($d) => $d['customer'])->implode(', ');
            $out[] = ['bad', 'Chase old debts: ' . $this->rs($r['debt']['age']['older']), 'Owed since before ' . Carbon::parse($before . '-01')->format('F') . ($old ? ". Start with {$old}." : '.')];
        }
        if ($r['totals']['unprinted']['records']) {
            $u = $r['totals']['unprinted'];
            $out[] = ['warn', 'Bills not printed: ' . $this->rs($u['amount']), $this->count($u['records'], 'record') . ' for ' . $this->count($u['customers'], 'customer') . ' had no printed bill at day end.'];
        }
        if ($r['stock'] && $r['stock']['left'] > 0) {
            $top = collect($r['stock']['rows'])->where('left', '>', 0)->take(3)->map(fn ($s) => "{$s['item']} ({$this->n($s['left'])}, {$s['supplier']})")->implode(', ');
            $out[] = ['warn', 'Sell or return ' . $this->n($r['stock']['left']) . ' packs left', $top . '.' . ($r['stock']['no_note'] ? ' ' . $this->count($r['stock']['no_note'], 'item') . ' with no note on what to do.' : '')];
        }
        if ($r['missing_customers']) {
            $m = collect($r['missing_customers']);
            $out[] = ['info', 'Call ' . $this->count($m->count(), 'regular customer') . ' who did not buy', $m->take(4)->map(fn ($x) => "{$x['customer']} (about {$this->rs($x['per_day'])} a day)")->implode(', ') . '.'];
        }
        if ($c && $c['soon']['count']) {
            $out[] = ['info', 'Coming in 7 days: ' . $this->rs($c['soon']['amount']) . ' in cheques', $this->count($c['soon']['count'], 'cheque') . ' to bank up to ' . Carbon::parse($r['as_of'])->addDays(7)->format('D j M') . '.'];
        }
        return $out;
    }

    /** What the figures say about the day: [tone, title, text]. */
    private function insights(array $r): array
    {
        $t = $r['totals'];
        if (!$t['records'] || $t['sales'] <= 0) {
            return [];
        }
        $out = [];
        $items = collect($r['items']);
        $best = $items->sortByDesc('profit')->first();
        if ($best && $best['profit'] > 0 && $t['profit'] > 0) {
            $out[] = ['good', "{$best['item']} earned the most", $this->rs($best['profit']) . ' profit, ' . round($best['profit'] / $t['profit'] * 100) . '% of the day, from ' . $this->n($best['weight']) . ' kg.'];
        }
        $loss = $r['lines']->filter(fn ($l) => $l['profit'] < -0.009);
        if ($loss->isNotEmpty()) {
            $out[] = ['bad', $this->count($loss->count(), 'sale') . ' below cost: ' . $this->rs(abs($loss->sum('profit'))) . ' lost', 'Items: ' . $loss->pluck('item')->unique()->take(4)->implode(', ') . '. Check the prices and supplier weights.'];
        }
        // Low margin only says something for items that matter (3% of sales or more)
        $big = $items->filter(fn ($i) => $i['sales'] >= $t['sales'] * 0.03);
        $low = $big->where('profit', '>=', 0)->sortBy('margin')->first();
        if ($big->count() >= 3 && $low && $low['margin'] < $t['margin'] * 0.6) {
            $out[] = ['warn', "Thin profit on {$low['item']}", number_format($low['margin'], 1) . '% against ' . number_format($t['margin'], 1) . '% for the whole day, on ' . $this->rs($low['sales']) . ' of sales.'];
        }
        $moved = $big->filter(fn ($i) => $i['price_change'] !== null && abs($i['price_change']) >= 10)->sortByDesc(fn ($i) => abs($i['price_change']))->first();
        if ($moved) {
            $up = $moved['price_change'] > 0;
            $out[] = ['info', "{$moved['item']} price " . ($up ? 'up ' : 'down ') . round(abs($moved['price_change'])) . '%', 'Average Rs. ' . number_format($moved['price'], 2) . '/kg, was Rs. ' . number_format($moved['price_before'], 2) . ' on the last trading day.'];
        }
        $wide = $big->filter(fn ($i) => $i['min_price'] > 0 && $i['max_price'] >= $i['min_price'] * 1.3)->sortByDesc(fn ($i) => $i['max_price'] / $i['min_price'])->first();
        if ($wide) {
            $out[] = ['info', "{$wide['item']} sold at very different prices", 'From Rs. ' . number_format($wide['min_price'], 2) . ' to Rs. ' . number_format($wide['max_price'], 2) . ' per kg on the same day.'];
        }
        $top = $r['customers'][0] ?? null;
        if ($top && count($r['customers']) >= 4 && $top['sales'] >= $t['sales'] * 0.3) {
            $out[] = ['warn', "{$top['customer']} is " . round($top['sales'] / $t['sales'] * 100) . '% of the day', 'A large share of the sales depends on one customer.'];
        }
        if ($r['received'] && $t['credit'] > 0) {
            $in = $r['received']['total'];
            $out[] = $in >= $t['credit']
                ? ['good', 'Collected more than was given on credit', $this->rs($in) . ' received against ' . $this->rs($t['credit']) . ' of new credit.']
                : ['warn', 'Customer credit grew by ' . $this->rs($t['credit'] - $in), $this->rs($t['credit']) . ' of new credit, ' . $this->rs($in) . ' received.'];
        }
        return $out;
    }

    private function section(string $name, callable $read, $empty = null)
    {
        try {
            return $read();
        } catch (\Throwable $e) {
            Log::warning("Daily report: {$name} left out: " . $e->getMessage());
            $this->skipped[] = $name;
            return $empty;
        }
    }

    private function isDate(string $d): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
    }

    private function rs($v): string
    {
        return 'Rs. ' . number_format((float) $v);
    }

    private function n($v): string
    {
        return rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    }

    private function count(int $n, string $word): string
    {
        return $n . ' ' . $word . ($n === 1 ? '' : 's');
    }
}
