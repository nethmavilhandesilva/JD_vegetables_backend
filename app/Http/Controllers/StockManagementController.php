<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stock Management page (bottom bar).
 * Per supplier and item: weight and packs sold, the goods bought (typed by hand), the difference,
 * and a note on what is done with the remaining balance.
 *  - no date range: today's sales (`sales` table)
 *  - date range:    `sales_histories` between the two dates
 * The typed values are saved for that exact period (from + to).
 */
class StockManagementController extends Controller
{
    /** Typed for each part of a balance on the Stock Balances page (where the remaining stock is sold). */
    private const SHOP_COLUMNS = ['shop_name', 'bill_received_name', 'supplier_gave'];
    /** Bill Received (date + amount) and Status (pending / paid), per part. */
    private const BILL_COLUMNS = ['bill_received_date', 'bill_received_amount', 'status'];

    /** GET /stock-management?from=YYYY-MM-DD&to=YYYY-MM-DD */
    public function index(Request $request)
    {
        $this->requireTable();
        [$from, $to, $isRange] = $this->period($request);

        return response()->json([
            'from' => $from, 'to' => $to, 'range' => $isRange, 'rows' => $this->rows($from, $to, $isRange),
            'charges_used' => $this->chargesUsed($from, $to, $isRange),
        ]);
    }

    /**
     * Advance / hire already deducted on the supplier bills printed for this period, per supplier.
     * Printing takes them off the supplier (so the next bill does not deduct them again); the page
     * adds them back so the amounts of the day stay shown.
     */
    private function chargesUsed(string $from, string $to, bool $isRange): array
    {
        try {
            if (!Schema::hasTable('supplier_bill_links')) {
                return [];
            }
            $query = $isRange
                ? DB::table('sales_histories')->whereBetween(DB::raw('DATE(Date)'), [$from, $to])
                : DB::table('sales');
            $billNos = $query->where('supplier_bill_printed', 'Y')
                ->whereNotNull('supplier_bill_no')->where('supplier_bill_no', '<>', '')
                ->distinct()->pluck('supplier_bill_no')->all();
            if (!$billNos) {
                return [];
            }
            $hasHire = Schema::hasColumn('supplier_bill_links', 'hire_amount');
            // The last link of each bill (a bill printed again gets a new link)
            $ids = DB::table('supplier_bill_links')->whereIn('bill_no', $billNos)->groupBy('bill_no')->selectRaw('MAX(id) AS id')->pluck('id');
            $out = [];
            foreach (DB::table('supplier_bill_links')->whereIn('id', $ids)->get() as $l) {
                $code = strtoupper(trim((string) $l->supplier_code));
                if ($code === '') {
                    continue;
                }
                $out[$code]['advance'] = round(($out[$code]['advance'] ?? 0) + (float) ($l->advance_amount ?? 0), 2);
                $out[$code]['hire'] = round(($out[$code]['hire'] ?? 0) + ($hasHire ? (float) ($l->hire_amount ?? 0) : 0), 2);
            }
            return $out;
        } catch (\Throwable $e) {
            report($e);
            return [];
        }
    }

    /** Sold / bought per supplier + item for a period, with the values saved for that period. */
    private function rows(string $from, string $to, bool $isRange)
    {
        $query = $isRange
            ? DB::table('sales_histories')->whereBetween(DB::raw('DATE(Date)'), [$from, $to])
            : DB::table('sales');

        $sold = $query
            ->whereNotNull('supplier_code')->where('supplier_code', '<>', '')
            ->groupBy('supplier_code', 'item_code')
            ->selectRaw('UPPER(TRIM(supplier_code)) AS supplier_code, item_code, MAX(item_name) AS item_name,
                         SUM(COALESCE(weight, 0)) AS sold_weight, SUM(COALESCE(packs, 0)) AS sold_packs')
            ->get();

        $saved = DB::table('stock_balances')
            ->where('period_from', $from)->where('period_to', $to)
            ->get()
            ->keyBy(fn ($r) => strtoupper(trim($r->supplier_code)) . '|' . $r->item_code);

        // supplier_code is grouped as written, upper-cased afterwards: merge "sk" and "SK"
        $rows = [];
        foreach ($sold as $r) {
            $key = $r->supplier_code . '|' . $r->item_code;
            if (!isset($rows[$key])) {
                $rows[$key] = ['supplier_code' => $r->supplier_code, 'item_code' => $r->item_code, 'item_name' => $r->item_name,
                               'sold_weight' => 0.0, 'sold_packs' => 0.0];
            }
            $rows[$key]['sold_weight'] += (float) $r->sold_weight;
            $rows[$key]['sold_packs'] += (float) $r->sold_packs;
        }
        // Records added by hand on the page (supplier + item with no sales in this period)
        foreach ($saved as $key => $s) {
            if (!isset($rows[$key])) {
                $rows[$key] = ['supplier_code' => strtoupper(trim($s->supplier_code)), 'item_code' => $s->item_code, 'item_name' => null,
                               'sold_weight' => 0.0, 'sold_packs' => 0.0, 'manual' => true];
            }
        }
        $missingNames = collect($rows)->filter(fn ($r) => empty($r['item_name']))->pluck('item_code')->unique()->values();
        if ($missingNames->isNotEmpty() && Schema::hasTable('items')) {
            $names = DB::table('items')->whereIn('no', $missingNames)->pluck('type', 'no');
            foreach ($rows as $k => $r) {
                if (empty($r['item_name'])) {
                    $rows[$k]['item_name'] = $names[$r['item_code']] ?? null;
                }
            }
        }

        return collect($rows)->map(function ($r, $key) use ($saved) {
            $s = $saved->get($key);
            return array_merge(['manual' => false], $r, [
                'sold_weight'   => round($r['sold_weight'], 2),
                'sold_packs'    => round($r['sold_packs'], 2),
                'bought_weight' => $s && $s->bought_weight !== null ? (float) $s->bought_weight : null,
                'bought_packs'  => $s && $s->bought_packs !== null ? (float) $s->bought_packs : null,
                'description'   => $s->description ?? null,
            ]);
        })->sortBy([['supplier_code', 'asc'], ['item_code', 'asc']])->values();
    }

    /**
     * Stock Balances page (bottom bar): the supplier + item rows of Stock Management with stock
     * left over (Balance = BP - SP above 0; BP is the sold packs until it is typed). A balance can
     * go to several shops: each part (allocation) has a quantity, shop, who received the bill and
     * what the supplier gave.
     * GET /stock-balances?from=YYYY-MM-DD&to=YYYY-MM-DD
     */
    public function balances(Request $request)
    {
        $this->requireTable();
        [$from, $to, $isRange] = $this->period($request);
        $parts = $this->hasAllocations()
            ? DB::table('stock_balance_allocations')->where('period_from', $from)->where('period_to', $to)->orderBy('id')->get()
                ->groupBy(fn ($a) => strtoupper(trim($a->supplier_code)) . '|' . $a->item_code)
            : collect();
        $rows = $this->balanceRows($from, $to, $isRange)->map(function ($r) use ($parts) {
            $list = $parts->get($r['supplier_code'] . '|' . $r['item_code'], collect())->map(fn ($a) => $this->partJson($a))->values();
            $r['allocations'] = $list;
            $r['allocated'] = round($list->sum(fn ($a) => (float) ($a['quantity'] ?? 0)), 2);
            return $r;
        });

        return response()->json([
            'from' => $from, 'to' => $to, 'range' => $isRange, 'rows' => $rows,
            'can_save' => $this->hasAllocations(),
            'can_save_bill' => $this->hasBillColumns(),
        ]);
    }

    /** POST /stock-balances/allocations { from, to, supplier_code, item_code, quantity, shop_name, bill_received_name, supplier_gave } */
    public function storeAllocation(Request $request)
    {
        $this->requireAllocations();
        $data = $this->validatedPart($request, true);
        [$from, $to, $isRange] = $this->period($request);
        $supplier = strtoupper(trim($data['supplier_code']));
        $item = trim($data['item_code']);
        $this->checkQuantity($from, $to, $isRange, $supplier, $item, $data['quantity'] ?? null, null);

        $id = DB::table('stock_balance_allocations')->insertGetId([
            'period_from' => $from, 'period_to' => $to, 'supplier_code' => $supplier, 'item_code' => $item,
        ] + $this->partValues($data) + ['created_at' => now(), 'updated_at' => now()]);
        return response()->json($this->partJson(DB::table('stock_balance_allocations')->find($id)), 201);
    }

    /** PUT /stock-balances/allocations/{id} { quantity, shop_name, bill_received_name, supplier_gave } */
    public function updateAllocation(Request $request, int $id)
    {
        $this->requireAllocations();
        $part = DB::table('stock_balance_allocations')->find($id);
        abort_unless($part, 404, 'This part was not found.');
        $data = $this->validatedPart($request, false);
        $from = substr((string) $part->period_from, 0, 10);
        $to = substr((string) $part->period_to, 0, 10);
        $this->checkQuantity($from, $to, $this->storedIsRange($from, $to), strtoupper(trim($part->supplier_code)), $part->item_code, $data['quantity'] ?? null, $id);

        DB::table('stock_balance_allocations')->where('id', $id)->update($this->partValues($data) + ['updated_at' => now()]);
        return response()->json($this->partJson(DB::table('stock_balance_allocations')->find($id)));
    }

    /** DELETE /stock-balances/allocations/{id} */
    public function destroyAllocation(int $id)
    {
        $this->requireAllocations();
        DB::table('stock_balance_allocations')->where('id', $id)->delete();
        return response()->json(['deleted' => true]);
    }

    /** Stock Management rows with stock left (quantity = BP - SP above 0). */
    private function balanceRows(string $from, string $to, bool $isRange)
    {
        return $this->rows($from, $to, $isRange)->map(function ($r) {
            $bought = $r['bought_packs'] ?? ($r['sold_packs'] > 0 ? $r['sold_packs'] : null);
            $r['quantity'] = $bought === null ? null : round($bought - $r['sold_packs'], 2);
            return $r;
        })->filter(fn ($r) => $r['quantity'] !== null && $r['quantity'] > 0.004)->values();
    }

    /** The parts of one balance together may not be more than the balance. */
    private function checkQuantity(string $from, string $to, bool $isRange, string $supplier, string $item, $quantity, ?int $exceptId): void
    {
        if ($quantity === null || $quantity === '') {
            return;
        }
        $row = $this->balanceRows($from, $to, $isRange)->first(fn ($r) => $r['supplier_code'] === $supplier && $r['item_code'] === $item);
        $balance = $row ? (float) $row['quantity'] : 0.0;
        $others = (float) DB::table('stock_balance_allocations')
            ->where('period_from', $from)->where('period_to', $to)
            ->whereRaw('UPPER(TRIM(supplier_code)) = ?', [$supplier])->where('item_code', $item)
            ->when($exceptId, fn ($q) => $q->where('id', '<>', $exceptId))
            ->sum('quantity');
        $left = round($balance - $others, 2);
        if ((float) $quantity > $left + 0.004) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'quantity' => 'Only ' . rtrim(rtrim(number_format(max(0, $left), 2, '.', ''), '0'), '.') . ' of the balance ' . rtrim(rtrim(number_format($balance, 2, '.', ''), '0'), '.') . ' is left for this shop.',
            ]);
        }
    }

    private function validatedPart(Request $request, bool $new): array
    {
        return $request->validate(($new ? [
            'from'          => 'nullable|date_format:Y-m-d',
            'to'            => 'nullable|date_format:Y-m-d',
            'supplier_code' => 'required|string|max:50',
            'item_code'     => 'required|string|max:50',
        ] : []) + [
            'quantity'           => 'nullable|numeric|gt:0|max:9999999999',
            'shop_name'          => 'nullable|string|max:150',
            'bill_received_name' => 'nullable|string|max:150',
            'supplier_gave'      => 'nullable|string|max:150',
            // Bill Received (date + amount) and Status (pending / paid)
            'bill_received_date'   => 'nullable|date_format:Y-m-d',
            'bill_received_amount' => 'nullable|numeric|min:0|max:9999999999',
            'status'               => 'nullable|in:pending,paid',
        ]);
    }

    private function partValues(array $data): array
    {
        $values = [];
        if (array_key_exists('quantity', $data)) {
            $values['quantity'] = $data['quantity'] === null || $data['quantity'] === '' ? null : round((float) $data['quantity'], 2);
        }
        foreach (self::SHOP_COLUMNS as $c) {
            if (array_key_exists($c, $data)) {
                $v = trim((string) ($data[$c] ?? ''));
                $values[$c] = $v === '' ? null : $v;
            }
        }
        $new = array_values(array_filter(self::BILL_COLUMNS, fn ($c) => array_key_exists($c, $data)));
        if ($new) {
            abort_unless($this->hasBillColumns(), 500, 'The Bill Received / Status columns could not be added to stock_balance_allocations.');
            if (in_array('bill_received_date', $new, true)) {
                $values['bill_received_date'] = $data['bill_received_date'] ?: null;
            }
            if (in_array('bill_received_amount', $new, true)) {
                $a = $data['bill_received_amount'];
                $values['bill_received_amount'] = $a === null || $a === '' ? null : round((float) $a, 2);
            }
            if (in_array('status', $new, true)) {
                $values['status'] = $data['status'] ?: null;
            }
        }
        return $values;
    }

    private function partJson($a): array
    {
        return [
            'id' => (int) $a->id,
            'quantity' => $a->quantity === null ? null : (float) $a->quantity,
            'shop_name' => $a->shop_name,
            'bill_received_name' => $a->bill_received_name,
            'supplier_gave' => $a->supplier_gave,
            'bill_received_date' => isset($a->bill_received_date) ? substr((string) $a->bill_received_date, 0, 10) : null,
            'bill_received_amount' => isset($a->bill_received_amount) ? (float) $a->bill_received_amount : null,
            'status' => $a->status ?? null,
        ];
    }

    /** A saved period is "today" (sales table) when it is the working day, otherwise sales history. */
    private function storedIsRange(string $from, string $to): bool
    {
        $working = substr((string) (Setting::value('value') ?? ''), 0, 10) ?: now()->toDateString();
        return !($from === $to && $from === $working);
    }

    /**
     * Bill Received / Status columns. When the SQL file was not imported they are added here
     * (same as database/sql/2026_12_30_stock_balance_allocations_bill_status.sql).
     */
    private function hasBillColumns(): bool
    {
        if (!$this->hasAllocations()) {
            return false;
        }
        if (Schema::hasColumns('stock_balance_allocations', self::BILL_COLUMNS)) {
            return true;
        }
        try {
            (include database_path('migrations/2026_12_30_000000_add_bill_received_and_status_to_stock_balance_allocations.php'))->up();
            $name = '2026_12_30_000000_add_bill_received_and_status_to_stock_balance_allocations';
            if (Schema::hasTable('migrations') && !DB::table('migrations')->where('migration', $name)->exists()) {
                DB::table('migrations')->insert(['migration' => $name, 'batch' => ((int) DB::table('migrations')->max('batch')) + 1]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
        return Schema::hasColumns('stock_balance_allocations', self::BILL_COLUMNS);
    }

    private function hasAllocations(): bool
    {
        return Schema::hasTable('stock_balance_allocations');
    }

    private function requireAllocations(): void
    {
        $this->requireTable();
        abort_unless($this->hasAllocations(), 500, 'Import database/sql/2026_12_29_stock_balance_allocations.sql first.');
    }

    /** PUT /stock-management { from, to, supplier_code, item_code, bought_weight, bought_packs, description } */
    public function save(Request $request)
    {
        $this->requireTable();
        $data = $request->validate([
            'from'          => 'nullable|date_format:Y-m-d',
            'to'            => 'nullable|date_format:Y-m-d',
            'supplier_code' => 'required|string|max:50',
            'item_code'     => 'required|string|max:50',
            // Removes a record added by hand (only its saved values; sales are never touched)
            'delete'        => 'nullable|boolean',
            'bought_weight' => 'nullable|numeric|min:0|max:9999999999',
            'bought_packs'  => 'nullable|numeric|min:0|max:9999999999',
            'description'   => 'nullable|string|max:2000',
        ]);
        [$from, $to] = $this->period($request);
        $supplier = strtoupper(trim($data['supplier_code']));
        $itemCode = trim($data['item_code']);
        if (!empty($data['delete'])) {
            DB::table('stock_balances')->where('period_from', $from)->where('period_to', $to)
                ->where('supplier_code', $supplier)->where('item_code', $itemCode)->delete();
            return response()->json(['ok' => true]);
        }

        DB::table('stock_balances')->updateOrInsert(
            ['period_from' => $from, 'period_to' => $to, 'supplier_code' => $supplier, 'item_code' => $itemCode],
            [
                'bought_weight' => array_key_exists('bought_weight', $data) && $data['bought_weight'] !== null ? round((float) $data['bought_weight'], 2) : null,
                'bought_packs'  => array_key_exists('bought_packs', $data) && $data['bought_packs'] !== null ? round((float) $data['bought_packs'], 2) : null,
                'description'   => isset($data['description']) && trim($data['description']) !== '' ? trim($data['description']) : null,
                'updated_at'    => now(),
                'created_at'    => now(),
            ]
        );
        return response()->json(['ok' => true]);
    }


    /** [from, to, isRange]: both dates given = range, otherwise the working date (today's sales) */
    private function period(Request $request): array
    {
        $ok = fn ($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
        $from = $request->input('from');
        $to = $request->input('to');
        $working = substr((string) (Setting::value('value') ?? ''), 0, 10);
        $day = $ok($working) ? $working : now()->toDateString();
        if ($ok($from) && $ok($to)) {
            // The working day chosen as the date: today's sales (not sales history)
            if ($from === $to && $from === $day) {
                return [$day, $day, false];
            }
            return $from <= $to ? [$from, $to, true] : [$to, $from, true];
        }
        return [$day, $day, false];
    }

    private function requireTable(): void
    {
        abort_unless(Schema::hasTable('stock_balances'), 500, 'Import database/sql/2026_12_06_stock_balances.sql first.');
    }
}
