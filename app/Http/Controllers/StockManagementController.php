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
    /** Columns typed on the Stock Balances page (where the remaining stock is sold). */
    private const SHOP_COLUMNS = ['shop_name', 'bill_received_name', 'supplier_gave'];

    /** GET /stock-management?from=YYYY-MM-DD&to=YYYY-MM-DD */
    public function index(Request $request)
    {
        $this->requireTable();
        [$from, $to, $isRange] = $this->period($request);

        return response()->json(['from' => $from, 'to' => $to, 'range' => $isRange, 'rows' => $this->rows($from, $to, $isRange)]);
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
            $row = array_merge(['manual' => false], $r, [
                'sold_weight'   => round($r['sold_weight'], 2),
                'sold_packs'    => round($r['sold_packs'], 2),
                'bought_weight' => $s && $s->bought_weight !== null ? (float) $s->bought_weight : null,
                'bought_packs'  => $s && $s->bought_packs !== null ? (float) $s->bought_packs : null,
                'description'   => $s->description ?? null,
            ]);
            foreach (self::SHOP_COLUMNS as $c) {
                $row[$c] = $s->{$c} ?? null;
            }
            return $row;
        })->sortBy([['supplier_code', 'asc'], ['item_code', 'asc']])->values();
    }

    /**
     * Stock Balances page (bottom bar): the supplier + item rows of Stock Management with stock
     * left over (Balance = BP - SP above 0; BP is the sold packs until it is typed), with the shop
     * the balance is sold in, who received the bill and what the supplier gave.
     * GET /stock-balances?from=YYYY-MM-DD&to=YYYY-MM-DD
     */
    public function balances(Request $request)
    {
        $this->requireTable();
        [$from, $to, $isRange] = $this->period($request);
        $rows = $this->rows($from, $to, $isRange)->map(function ($r) {
            $bought = $r['bought_packs'] ?? ($r['sold_packs'] > 0 ? $r['sold_packs'] : null);
            $r['quantity'] = $bought === null ? null : round($bought - $r['sold_packs'], 2);
            return $r;
        })->filter(fn ($r) => $r['quantity'] !== null && $r['quantity'] > 0.004)->values();

        return response()->json([
            'from' => $from, 'to' => $to, 'range' => $isRange, 'rows' => $rows,
            'can_save' => $this->hasShopColumns(),
        ]);
    }

    /** PUT /stock-balances { from, to, supplier_code, item_code, shop_name, bill_received_name, supplier_gave } */
    public function saveBalance(Request $request)
    {
        $this->requireTable();
        abort_unless($this->hasShopColumns(), 500, 'Import database/sql/2026_12_29_stock_balances_shop_columns.sql first.');
        $data = $request->validate([
            'from'               => 'nullable|date_format:Y-m-d',
            'to'                 => 'nullable|date_format:Y-m-d',
            'supplier_code'      => 'required|string|max:50',
            'item_code'          => 'required|string|max:50',
            'shop_name'          => 'nullable|string|max:150',
            'bill_received_name' => 'nullable|string|max:150',
            'supplier_gave'      => 'nullable|string|max:150',
        ]);
        [$from, $to] = $this->period($request);
        $key = ['period_from' => $from, 'period_to' => $to,
                'supplier_code' => strtoupper(trim($data['supplier_code'])), 'item_code' => trim($data['item_code'])];
        // Only these three columns change (BP and the note stay as they are)
        $values = [];
        foreach (self::SHOP_COLUMNS as $c) {
            if (array_key_exists($c, $data)) {
                $v = trim((string) ($data[$c] ?? ''));
                $values[$c] = $v === '' ? null : $v;
            }
        }
        $values['updated_at'] = now();
        if (DB::table('stock_balances')->where($key)->exists()) {
            DB::table('stock_balances')->where($key)->update($values);
        } else {
            DB::table('stock_balances')->insert($key + $values + ['created_at' => now()]);
        }
        return response()->json(['ok' => true]);
    }

    private function hasShopColumns(): bool
    {
        return Schema::hasColumns('stock_balances', self::SHOP_COLUMNS);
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
        if ($ok($from) && $ok($to)) {
            return $from <= $to ? [$from, $to, true] : [$to, $from, true];
        }
        $working = substr((string) (Setting::value('value') ?? ''), 0, 10);
        $day = $ok($working) ? $working : now()->toDateString();
        return [$day, $day, false];
    }

    private function requireTable(): void
    {
        abort_unless(Schema::hasTable('stock_balances'), 500, 'Import database/sql/2026_12_06_stock_balances.sql first.');
    }
}
