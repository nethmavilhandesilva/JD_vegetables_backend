<?php

namespace App\Http\Controllers;

use App\Models\IncomeExpenses;
use App\Models\Supplier;
use App\Models\SupplierLoan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Supplier Report (Farmer Report button): everything about one supplier in one place.
 * Codes are compared without case / spaces, and do not have to be in the suppliers table.
 */
class SupplierFullReportController extends Controller
{
    /** Bag cost per bag printed on New Supplier Bills (BAG_COST_PER_PACK on that page). */
    private const BAG_COST = 40;

    /** Tables (besides suppliers) whose supplier codes can be picked: table => code column. */
    private const CODE_TABLES = [
        'sales' => 'supplier_code',
        'sales_histories' => 'supplier_code',
        'new_supplier_bills' => 'supplier_code',
        'history_new_supplier_bills' => 'supplier_code',
        'supplier_loans' => 'code',
        'supplier_manual_loans' => 'supplier_code',
        'income_expenses' => 'supplier_code',
    ];

    /** Every supplier code that is registered or has records: [{ id, code, name }]. */
    public function codes(): JsonResponse
    {
        $list = [];
        foreach (Supplier::get(['id', 'code', 'name']) as $s) {
            $code = $this->clean($s->code);
            if ($code !== '') {
                $list[$code] = ['id' => $s->id, 'code' => $code, 'name' => $s->name];
            }
        }
        foreach (self::CODE_TABLES as $table => $column) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, $column)) {
                continue;
            }
            $query = DB::table($table)->whereNotNull($column);
            if (Schema::hasColumn($table, 'bill_type')) {
                $query->where('bill_type', '<>', 'customer'); // customer bills keep the customer code here
            }
            foreach ($query->distinct()->pluck($column) as $value) {
                $code = $this->clean($value);
                if ($code !== '' && !isset($list[$code])) {
                    $list[$code] = ['id' => 'code-' . $code, 'code' => $code, 'name' => null];
                }
            }
        }
        ksort($list, SORT_STRING);

        return response()->json(array_values($list));
    }

    public function show(Request $request): JsonResponse
    {
        $request->validate(['code' => 'required|string|max:255']);
        $code = $this->clean($request->query('code'));
        $supplier = Supplier::whereRaw('UPPER(TRIM(code)) = ?', [$code])->first();

        // Same bills and amounts as Accounts > Suppliers (today's sales + sales history).
        // The lines are sent once, in `sales`; each has its supplier_bill_no.
        $bills = collect(app(AccountsController::class)->supplierBills($code)->getData(true)['bills']);
        $sales = $bills->flatMap(fn ($b) => $b['lines'])->sortByDesc(fn ($l) => (string) $l['Date'])->values();
        $bills = $bills->map(fn ($b) => collect($b)->except('lines')->all())->values();

        $payments = SupplierLoan::whereRaw('UPPER(TRIM(code)) = ?', [$code])->orderByDesc('created_at')->get();
        $newBills = $this->newSupplierBills($code);
        $farmerLoans = $this->farmerLoans($code);
        $manualLoans = $this->manualLoans($code);

        if (!$supplier && $bills->isEmpty() && $payments->isEmpty() && $newBills->isEmpty()
            && $farmerLoans->isEmpty() && $manualLoans->isEmpty()) {
            return response()->json(['success' => false, 'message' => "Supplier {$code} was not found."], 404);
        }

        return response()->json([
            'success' => true,
            'profile' => [
                'code' => $code,
                'name' => $supplier->name ?? $code,
                'address' => $supplier->address ?? null,
                'telephone_no' => $supplier->telephone_no ?? null,
                'profile_pic' => $supplier->profile_pic ?? null,
                'advance_amount' => (float) ($supplier->advance_amount ?? 0),
                'hire_amount' => (float) ($supplier->hire_amount ?? 0),
            ],
            'bills' => $bills,
            'sales' => $sales,
            'loans' => $payments, // payments saved for the supplier's bills (supplier_loans)
            'new_bills' => $newBills,
            'farmer_loans' => $farmerLoans,
            'manual_loans' => $manualLoans,
        ]);
    }

    /** New Supplier Bills (open and moved to history), with the bag cost the printed bill adds. */
    private function newSupplierBills(string $code): Collection
    {
        $rows = collect();
        $tables = [
            'new_supplier_bills' => ['new_supplier_bill_items', 'new_supplier_bill_id'],
            'history_new_supplier_bills' => ['history_new_supplier_bill_items', 'history_new_supplier_bill_id'],
        ];
        foreach ($tables as $table => [$itemTable, $key]) {
            if (!Schema::hasTable($table) || !Schema::hasTable($itemTable)) {
                continue;
            }
            $query = DB::table($table)->whereRaw('UPPER(TRIM(supplier_code)) = ?', [$code]);
            if (Schema::hasColumn($table, 'bill_type')) {
                $query->where('bill_type', '<>', 'customer');
            }
            $found = $query->get();
            // Same rule as the printed bill: no bag cost for BOX items
            $bags = DB::table($itemTable)->whereIn($key, $found->pluck('id'))
                ->whereRaw("UPPER(COALESCE(NULLIF(item_name, ''), item_code)) NOT LIKE '%BOX%'")
                ->groupBy($key)->selectRaw("{$key} AS bill_id, SUM(packs) AS bags")->pluck('bags', 'bill_id');

            foreach ($found as $b) {
                $bagCost = round((float) ($bags[$b->id] ?? 0) * self::BAG_COST, 2);
                $rows->push([
                    'key' => $table . '-' . $b->id,
                    'bill_no' => $b->bill_no,
                    'date' => substr((string) $b->bill_date, 0, 10),
                    'packs' => (float) $b->total_packs,
                    'weight' => (float) $b->total_weight,
                    'gross' => (float) $b->gross_amount,
                    'commission' => (float) ($b->commission_amount ?? 0),
                    'deductions' => (float) $b->deductions,
                    'bag_cost' => $bagCost,
                    'total' => round((float) $b->net_amount + $bagCost, 2),
                    'paid' => (float) $b->paid_amount,
                    'payment_type' => $b->payment_type ?? 'credit',
                    'printed' => (bool) ($b->is_printed ?? true),
                ]);
            }
        }
        return $rows->sortByDesc('date')->values();
    }

    /**
     * Farmer loans from Give / Take Loans. given = money out (farmer_today), otherwise paid back
     * (farmer_old). Returned cheques are left out, as in the farmer's loan total.
     */
    private function farmerLoans(string $code): Collection
    {
        if (!Schema::hasTable('income_expenses') || !Schema::hasColumn('income_expenses', 'supplier_code')) {
            return collect();
        }
        $query = IncomeExpenses::whereRaw('UPPER(TRIM(supplier_code)) = ?', [$code])
            ->whereIn('loan_type', ['farmer_old', 'farmer_today']);
        if (Schema::hasColumn('income_expenses', 'status')) {
            $query->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'return'));
        }
        return $query->orderByDesc('created_at')->get()->map(fn ($l) => [
            'id' => $l->id,
            'date' => substr((string) ($l->Date ?? $l->date ?? $l->created_at), 0, 10),
            'given' => $l->loan_type === 'farmer_today',
            'amount' => abs((float) $l->amount),
            'bill_no' => $l->bill_no,
            'description' => $l->description,
            'method' => $l->settling_way,
            'cheque_no' => $l->cheque_no,
            'bank' => $l->bank,
        ])->sortByDesc('date')->values();
    }

    /** Loans typed in on the Supplier Loans page. */
    private function manualLoans(string $code): Collection
    {
        if (!Schema::hasTable('supplier_manual_loans') || !Schema::hasTable('supplier_manual_loan_settlements')) {
            return collect();
        }
        return collect(app(ManualLoanController::class)->supplierLoans()->getData(true)['loans'])
            ->where('code', $code)->values();
    }

    private function clean($code): string
    {
        return strtoupper(trim((string) $code));
    }
}
