<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Customer;
use App\Models\CustomersLoan;
use App\Models\IncomeExpenses;
use App\Models\Sale; // Added import for Sale
use App\Models\GrnEntry;
use App\Models\Setting;
use Carbon\Carbon;
use Mpdf\Mpdf;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\LoanReportExport;
use Illuminate\Http\JsonResponse; // Added import for JsonResponse

class CustomersLoanController extends Controller
{
    /**
     * Resolve the customer of a loan from either a selected customer_id or a typed-in
     * name. A typed name that matches an existing customer's short_name is linked to
     * that customer; otherwise the name is stored on its own with no customer_id.
     *
     * @return array [customerId|null, customerShortName|null]
     */
    private function resolveCustomer(array $validated): array
    {
        if (!empty($validated['customer_id'])) {
            $customer = Customer::find($validated['customer_id']);
            return [$validated['customer_id'], $customer ? $customer->short_name : null];
        }

        $typedName = strtoupper(trim($validated['customer_short_name'] ?? ''));
        if ($typedName === '') {
            return [null, null];
        }

        $customer = Customer::where('short_name', $typedName)->first();
        return $customer ? [$customer->id, $customer->short_name] : [null, $typedName];
    }

    /**
     * Farmer of a farmer_old / farmer_today loan: a selected supplier code or a
     * typed-in farmer name, stored upper-cased in supplier_code.
     */
    private function resolveFarmerCode(array $validated, string $loanType): ?string
    {
        if (!in_array($loanType, ['farmer_old', 'farmer_today'])) {
            return null;
        }
        $code = strtoupper(trim($validated['supplier_code'] ?? ''));
        return $code === '' ? null : $code;
    }

    /**
     * Helper to fetch loans for a specific date.
     */
    private function fetchTodayLoans($date)
    {
        return $this->fetchLoans($date, $date);
    }

    /**
     * Loans between two dates (Date column, inclusive); no dates = all records.
     */
    private function fetchLoans($start = null, $end = null)
    {
        // Start the query to fetch loans with related customers
        $query = IncomeExpenses::with('customer')
            ->where('loan_type', '!=', 'returns');
        if ($start) {
            $query->whereRaw('DATE(`Date`) BETWEEN ? AND ?', [$start, $end ?? $start]);
        }

        // Execute the query
        $loans = $query->orderBy('Date', 'desc')->orderBy('created_at', 'desc')->orderBy('id', 'desc')->get();

        // Format loans for the frontend table
        return $loans->map(function ($loan) {
            return [
                'id' => $loan->id, // Use IncomeExpenses ID for Edit/Delete
                'status' => $loan->status ?? null, // 'settled' = fully settled with the Settle button
                // Farmer loan: settled so far (part settlements) and what is left
                'settled_amount' => $loan->loan_type === 'farmer_old' ? $this->settledSoFar($loan, array_key_exists('settled_amount', $loan->getAttributes())) : null,
                'date' => $loan->Date ? substr((string) $loan->Date, 0, 10) : ($loan->created_at ? $loan->created_at->toDateString() : null),
                'customer_id' => $loan->customer_id,
                'loan_type' => $loan->loan_type,
                'description' => $loan->description,
                'amount' => (float) $loan->amount, // Keep original sign for logic
                'display_amount' => number_format(abs($loan->amount), 2), // Display absolute value
                'customer_short_name' => $loan->customer_short_name ?? $loan->supplier_code,
                'supplier_code' => $loan->supplier_code,
                'bill_no' => $loan->bill_no,
                'settling_way' => $loan->settling_way,
                'cheque_no' => $loan->cheque_no,
                'bank' => $loan->bank,
                'cheque_date' => $loan->cheque_date,
                'grn_code' => $loan->grn_code ?? null,
                'wasted_packs' => $loan->wasted_packs ?? null,
                'wasted_weight' => $loan->wasted_weight ?? null,
            ];
        });
    }

    /**
     * Provides all data needed for initial page load (customers, grncodes, loans).
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function getInitialData(Request $request)
    {
        // Fetch distinct codes from GrnEntry for the wasted dropdown
        $grnCodes = GrnEntry::distinct()->pluck('code');

        // Get the date from Setting model or use today as fallback
        $settingDate = Setting::value('value') ?? now()->toDateString();

        // ?date=YYYY-MM-DD shows the records of that day (Date column); default: the working day
        $date = $settingDate;
        if ($request->filled('date') && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('date'))) {
            $date = $request->query('date');
        }

        $isDay = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v);
        $start = $isDay($request->query('start_date')) ? $request->query('start_date') : null;
        $end = $isDay($request->query('end_date')) ? $request->query('end_date') : null;

        if ($start || $end || $request->boolean('all')) {
            // ?all=1: every record, newest first; ?start_date=&end_date= limits it to a range
            if ($start && $end && $start > $end) {
                [$start, $end] = [$end, $start];
            }
            $loans = $this->fetchLoans($start ?? $end, $end ?? $start);
            $date = null;
        } else {
            $loans = $this->fetchTodayLoans($date);
        }

        return response()->json([
            'grnCodes' => $grnCodes,
            'loans' => $loans,
            'settingDate' => $settingDate,
            'date' => $date,
            'start_date' => $start ?? $end,
            'end_date' => $end ?? $start,
        ]);
    }

    /**
     * Detailed loan report from income_expenses (Date column).
     * GET /customers-loans/detailed-report?start_date=&end_date=&code=&loan_type=
     * code matches the customer short name or the supplier (farmer) code.
     */
    public function detailedReport(Request $request)
    {
        $data = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date'   => 'nullable|date_format:Y-m-d',
            'code'       => 'nullable|string|max:255',
            'loan_type'  => 'nullable|string|max:50',
        ]);
        $start = $data['start_date'] ?? $data['end_date'] ?? null;
        $end = $data['end_date'] ?? $start;

        $query = IncomeExpenses::query();
        if ($start) {
            $query->whereRaw('DATE(`Date`) BETWEEN ? AND ?', [$start, $end]);
        }
        if (!empty($data['code'])) {
            $code = strtoupper(trim($data['code']));
            $query->where(function ($q) use ($code) {
                $q->whereRaw('UPPER(TRIM(customer_short_name)) = ?', [$code])
                  ->orWhereRaw('UPPER(TRIM(supplier_code)) = ?', [$code]);
            });
        }
        if (!empty($data['loan_type'])) {
            $query->where('loan_type', $data['loan_type']);
        }

        $rows = $query->orderBy('Date')->orderBy('created_at')->limit(5000)->get()->map(fn ($l) => [
            'id' => $l->id,
            'date' => $l->Date ? substr((string) $l->Date, 0, 10) : ($l->created_at ? $l->created_at->toDateString() : null),
            'time' => $l->created_at ? $l->created_at->format('H:i') : null,
            'loan_type' => $l->loan_type,
            'code' => $l->customer_short_name ?: $l->supplier_code,
            'customer_short_name' => $l->customer_short_name,
            'supplier_code' => $l->supplier_code,
            'description' => $l->description,
            'bill_no' => $l->bill_no,
            'settling_way' => $l->settling_way,
            'cheque_no' => $l->cheque_no,
            'bank' => $l->bank,
            'cheque_date' => $l->cheque_date,
            'amount' => (float) $l->amount,
        ]);

        $byType = $rows->groupBy('loan_type')->map(fn ($g, $type) => [
            'loan_type' => $type,
            'count' => $g->count(),
            'total' => round($g->sum(fn ($r) => abs($r['amount'])), 2),
        ])->values();

        return response()->json([
            'start_date' => $start,
            'end_date' => $end,
            'rows' => $rows->values(),
            'by_type' => $byType,
            'count' => $rows->count(),
        ]);
    }

    /**
     * Store a newly created resource in storage. (API version)
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request): JsonResponse
    {
        $settingDate = Setting::value('value') ?? now()->toDateString();

        // Base validation rules
        $rules = [
            'loan_type' => 'required|string|in:old,today,farmer_old,farmer_today,ingoing,outgoing,grn_damage,returns',
            'settling_way' => 'nullable|string|in:cash,cheque',
            'customer_id' => 'nullable|exists:customers,id',
            'customer_short_name' => 'nullable|string|max:255',
            'supplier_code' => 'nullable|string|max:255',
            'amount' => 'nullable|numeric',
            'description' => 'nullable|string|max:255',
            'bill_no' => 'nullable|string|max:255',
            'cheque_no' => 'nullable|string|max:255',
            'bank' => 'nullable|string|max:255',
            'cheque_date' => 'nullable|date',
            'wasted_code' => 'nullable|string',
            'wasted_packs' => 'nullable|numeric',
            'wasted_weight' => 'nullable|numeric',
            'return_grn_code' => 'nullable|string',
            'return_item_code' => 'nullable|string',
            'return_bill_no' => 'nullable|string',
            'return_weight' => 'nullable|numeric',
            'return_packs' => 'nullable|numeric',
            'return_reason' => 'nullable|string|max:255',
        ];

        $loanType = $request->input('loan_type');
        $settlingWay = $request->input('settling_way');

        // Conditional validation
        if ($loanType === 'ingoing' || $loanType === 'outgoing') {
            $rules['amount'] = 'required|numeric';
        } elseif ($loanType === 'grn_damage') {
            $rules['wasted_code'] = 'required|string';
            $rules['wasted_packs'] = 'required|numeric';
            $rules['wasted_weight'] = 'required|numeric';
        } elseif ($loanType === 'returns') {
            // Returns validation
            $rules['return_grn_code'] = 'required|string';
            $rules['return_bill_no'] = 'required|string';
            $rules['return_weight'] = 'required|numeric';
            $rules['return_packs'] = 'required|numeric';
        } else {
            $rules['amount'] = 'required|numeric';
            if (in_array($loanType, ['farmer_old', 'farmer_today'])) {
                $rules['supplier_code'] = 'required|string|max:255';
            }
            if ($settlingWay === 'cheque') {
                $rules['cheque_no'] = 'required|string|max:255';
                $rules['bank'] = 'required|string|max:255';
                $rules['cheque_date'] = 'required|date';
            }
        }

        $validated = $request->validate($rules);

        // --- Handle GRN Damage ---
        if ($loanType === 'grn_damage') {
            $grnEntry = GrnEntry::where('code', $validated['wasted_code'])->first();

            if (!$grnEntry) {
                return response()->json(['message' => 'GRN code not found.'], 404);
            }

            // Calculate change in stock
            $grnEntry->packs = max(0, $grnEntry->packs - $validated['wasted_packs']);
            $grnEntry->weight = max(0, $grnEntry->weight - $validated['wasted_weight']);

            // Record the wasted values
            $grnEntry->wasted_packs = ($grnEntry->wasted_packs ?? 0) + $validated['wasted_packs'];
            $grnEntry->wasted_weight = ($grnEntry->wasted_weight ?? 0) + $validated['wasted_weight'];
            $grnEntry->save();

            return response()->json(['message' => 'GRN stock and waste details updated successfully!'], 200);
        }

        // --- Handle Returns ---
        if ($loanType === 'returns') {
            $incomeExpense = new IncomeExpenses();
            $incomeExpense->loan_type = 'returns';
            $incomeExpense->GRN_Code = $validated['return_grn_code'];
            $incomeExpense->Item_Code = $validated['return_item_code'];
            $incomeExpense->Bill_no = $validated['return_bill_no'];
            $incomeExpense->weight = $validated['return_weight'];
            $incomeExpense->packs = $validated['return_packs'];
            $incomeExpense->Reason = $validated['return_reason'] ?? null;
            $incomeExpense->amount = 0; // Returns typically don't affect balance directly, but are recorded.
            $incomeExpense->type = 'expense';
            $incomeExpense->date = $settingDate;
            $incomeExpense->ip_address = $request->ip();
            $incomeExpense->save();

            return response()->json(['message' => 'Return record added successfully!'], 201);
        }

        // --- Resolve the customer (selected or typed-in name) ---
        [$customerId, $customerShortName] = $this->resolveCustomer($validated);

        // --- Create IncomeExpenses record for all non-GRN, non-Return types ---
        $incomeExpense = new IncomeExpenses();
        $incomeExpense->loan_type = $loanType;
        $incomeExpense->customer_id = $customerId;
        $incomeExpense->description = $validated['description'];
        $incomeExpense->bill_no = $validated['bill_no'] ?? null;
        $incomeExpense->cheque_no = $validated['cheque_no'] ?? null;
        $incomeExpense->bank = $validated['bank'] ?? null;
        $incomeExpense->cheque_date = $validated['cheque_date'] ?? null;
        $incomeExpense->settling_way = $validated['settling_way'] ?? 'cash';
        $incomeExpense->customer_short_name = $customerShortName;
        $incomeExpense->supplier_code = $this->resolveFarmerCode($validated, $loanType);
        $incomeExpense->date = $settingDate;
        $incomeExpense->ip_address = $request->ip();

        if ($loanType === 'ingoing') {
            $incomeExpense->amount = $validated['amount'];
            $incomeExpense->type = 'income';
        } elseif ($loanType === 'outgoing') {
            $incomeExpense->amount = -$validated['amount'];
            $incomeExpense->type = 'expense';
        } elseif ($loanType === 'old') { // Customer paying back a loan
            $incomeExpense->amount = $validated['amount'];
            $incomeExpense->type = 'income';
        } elseif ($loanType === 'today') { // Customer taking a new loan
            $incomeExpense->amount = -$validated['amount'];
            $incomeExpense->type = 'expense';
        } elseif ($loanType === 'farmer_old') { // Farmer paying back a loan
            $incomeExpense->amount = $validated['amount'];
            $incomeExpense->type = 'income';
        } elseif ($loanType === 'farmer_today') { // Farmer taking a new loan
            $incomeExpense->amount = -$validated['amount'];
            $incomeExpense->type = 'expense';
        }

        $incomeExpense->save();

        // If it's a loan (old or today), also save to CustomersLoan table (legacy/reporting)
        if (in_array($loanType, ['old', 'today']) && ($incomeExpense->customer_id || $incomeExpense->customer_short_name)) {
            $loan = new CustomersLoan();
            $loan->fill($incomeExpense->getAttributes());
            $loan->amount = abs($validated['amount']); // Loans table traditionally stores absolute amount
            $loan->loan_type = $loanType;
            $loan->save();
            $incomeExpense->loan_id = $loan->id;
            $incomeExpense->save();
        }


       return response()->json([], 201);
    }


    public function updateApi(Request $request, $id)
    {
        // NOTE: The request needs the ID to be passed either in URL or form data
        // The frontend passes it in the URL and spoofs PUT via POST with {id}

        // Base validation rules
        $rules = [
            'loan_type' => 'required|string|in:old,today,farmer_old,farmer_today,ingoing,outgoing,grn_damage',
            'settling_way' => 'nullable|string|in:cash,cheque',
            'customer_id' => 'nullable|exists:customers,id',
            'customer_short_name' => 'nullable|string|max:255',
            'supplier_code' => 'nullable|string|max:255',
            'amount' => 'nullable|numeric|min:0', // Allows 0 amount for GRN
            'description' => 'required|string|max:255',
            'bill_no' => 'nullable|string|max:255',
            'cheque_no' => 'nullable|string|max:255',
            'bank' => 'nullable|string|max:255',
            'cheque_date' => 'nullable|date',
            'wasted_code' => 'nullable|string',
            'wasted_packs' => 'nullable|numeric',
            'wasted_weight' => 'nullable|numeric',
        ];

        // Conditional validation (adjusting rules for required fields)
        if (in_array($request->input('loan_type'), ['ingoing', 'outgoing'])) {
            $rules['amount'] = 'required|numeric';
            $rules['customer_id'] = 'nullable';
        } elseif ($request->input('loan_type') === 'grn_damage') {
            $rules['amount'] = 'nullable';
            $rules['wasted_code'] = 'required|string';
            $rules['wasted_packs'] = 'required|numeric';
            $rules['wasted_weight'] = 'required|numeric';
            $rules['description'] = 'nullable|string|max:255';
        } elseif (in_array($request->input('loan_type'), ['farmer_old', 'farmer_today'])) {
            $rules['amount'] = 'required|numeric';
            $rules['supplier_code'] = 'required|string|max:255';
        } else {
            $rules['amount'] = 'required|numeric';
            $rules['customer_id'] = 'nullable|required_without:customer_short_name|exists:customers,id';
            $rules['customer_short_name'] = 'nullable|required_without:customer_id|string|max:255';
        }

        $validated = $request->validate($rules);

        // Find the IncomeExpense record
        $incomeExpense = IncomeExpenses::findOrFail($id);

        // Try to get related loan if exists
        $loan = $incomeExpense->loan_id ? CustomersLoan::find($incomeExpense->loan_id) : null;

        [$customerId, $customerShortName] = $this->resolveCustomer($validated);

        // --- Update IncomeExpenses (Primary Record) ---
        $incomeExpense->loan_type = $validated['loan_type'];
        $incomeExpense->customer_id = $customerId;
        $incomeExpense->description = $validated['description'] ?? 'N/A';
        $incomeExpense->bill_no = $validated['bill_no'] ?? null;
        $incomeExpense->cheque_no = $validated['cheque_no'] ?? null;
        $incomeExpense->bank = $validated['bank'] ?? null;
        $incomeExpense->cheque_date = $validated['cheque_date'] ?? null;
        $incomeExpense->settling_way = $validated['settling_way'] ?? 'cash';
        $incomeExpense->customer_short_name = $customerShortName;
        $incomeExpense->supplier_code = $this->resolveFarmerCode($validated, $validated['loan_type']);
        $incomeExpense->ip_address = $request->ip();

        if (in_array($validated['loan_type'], ['ingoing', 'old', 'farmer_old'])) {
            $incomeExpense->amount = $validated['amount'];
            $incomeExpense->type = 'income';
        } elseif (in_array($validated['loan_type'], ['outgoing', 'today', 'farmer_today'])) {
            $incomeExpense->amount = -$validated['amount'];
            $incomeExpense->type = 'expense';
        } elseif ($validated['loan_type'] === 'grn_damage') {
            // For simplicity, we assume a zero-value entry for tracking GRN changes
            $incomeExpense->amount = 0;
            $incomeExpense->type = 'expense';
            $incomeExpense->description = $validated['description'] ?? ("GRN Damage: " . $validated['wasted_code']);
        }

        $incomeExpense->save();

        // --- Update CustomersLoan (Secondary Record, if linked) ---
        if ($loan && !in_array($validated['loan_type'], ['old', 'today'])) {
            // No longer a customer loan (e.g. changed to a farmer loan): drop the customer loan copy
            $loan->delete();
            $incomeExpense->loan_id = null;
            $incomeExpense->save();
        } elseif ($loan) {
            // Apply the same updates to the CustomersLoan record
            $loan->fill($incomeExpense->getAttributes());
            $loan->amount = abs($validated['amount']);
            $loan->save();
        }

       return response()->json([], 201);

    }


    public function destroy($id): JsonResponse
    {
        // Find the IncomeExpense record
        $incomeExpense = IncomeExpenses::findOrFail($id);

        // Check if linked loan exists
        if ($incomeExpense->loan_id) {
            $loan = CustomersLoan::find($incomeExpense->loan_id);

            if ($loan) {
                $loan->delete();
            }
        }

        // Delete the income/expense record
        $incomeExpense->delete();

        return response()->json(['message' => 'Record deleted successfully!'], 200);
    }

    public function getTotalLoanAmount($customerId): JsonResponse
    {
        $totals = IncomeExpenses::where('customer_id', $customerId)
            ->where(function ($q) {
                $q->whereNull('status')
                    ->orWhere('status', '!=', 'return');
            })
            ->selectRaw("
                SUM(CASE WHEN loan_type = 'today' THEN amount ELSE 0 END) AS today_sum,
                SUM(CASE WHEN loan_type = 'old' THEN amount ELSE 0 END) AS old_sum
            ")
            ->first();

        // today_sum holds negative values (loans given), old_sum holds positive values (loans repaid)
        $todaySum = (float) ($totals->today_sum ?? 0);
        $oldSum = (float) ($totals->old_sum ?? 0);

        $totalAmount = $todaySum + $oldSum; // Sum of expenses (negative) and income (positive)

        return response()->json([
            'old_sum' => $oldSum,
            'today_sum' => $todaySum,
            'total_amount' => $totalAmount, // This should be negative if the customer owes money
        ]);
    }

    /**
     * Running loan total for a typed-in customer name (no customer record).
     * Same sign rules as getTotalLoanAmount: negative means the customer owes money.
     */
    public function getTotalLoanAmountByName(Request $request): JsonResponse
    {
        $name = strtoupper(trim((string) $request->query('name', '')));

        $totals = IncomeExpenses::where('customer_short_name', $name)
            ->where(function ($q) {
                $q->whereNull('status')
                    ->orWhere('status', '!=', 'return');
            })
            ->selectRaw("
                SUM(CASE WHEN loan_type = 'today' THEN amount ELSE 0 END) AS today_sum,
                SUM(CASE WHEN loan_type = 'old' THEN amount ELSE 0 END) AS old_sum
            ")
            ->first();

        $todaySum = (float) ($totals->today_sum ?? 0);
        $oldSum = (float) ($totals->old_sum ?? 0);

        return response()->json([
            'old_sum' => $oldSum,
            'today_sum' => $todaySum,
            'total_amount' => $todaySum + $oldSum,
        ]);
    }

    /**
     * Running loan total for a farmer, from the farmer_old / farmer_today entries.
     * Same sign rules as getTotalLoanAmount: negative means the farmer owes money.
     */
    /**
     * Settle button of a farmer loan. Settles on the same record, no new record is added:
     *  { amount: X }  the farmer settles X now. settled_amount goes up by X; when it reaches the
     *                 loan amount the record is fully settled (status 'settled').
     *  { undo: true } clears the settlement (nothing settled).
     *  { settled: true|false } (older screens) settles the rest / clears it.
     * POST /customers-loans/{id}/settle
     */
    public function settleLoan(Request $request, $id): JsonResponse
    {
        $data = $request->validate([
            'amount'  => 'nullable|numeric|gt:0',
            'undo'    => 'nullable|boolean',
            'settled' => 'nullable|boolean',
        ]);
        $schema = \Illuminate\Support\Facades\Schema::class;
        if (!$schema::hasColumn('income_expenses', 'status')) {
            return response()->json(['message' => 'The income_expenses table has no status column.'], 500);
        }
        $hasSettled = $schema::hasColumn('income_expenses', 'settled_amount');

        return \Illuminate\Support\Facades\DB::transaction(function () use ($data, $id, $hasSettled) {
            $loan = IncomeExpenses::lockForUpdate()->findOrFail($id);
            if ($loan->loan_type !== 'farmer_old') {
                return response()->json(['message' => 'Only a farmer loan can be settled here.'], 422);
            }
            if ($loan->status === 'return') {
                return response()->json(['message' => 'This loan was a returned cheque.'], 422);
            }
            $loanAmount = round(abs((float) $loan->amount), 2);
            $already = $this->settledSoFar($loan, $hasSettled);

            if (!empty($data['undo']) || (array_key_exists('settled', $data) && $data['settled'] === false)) {
                $newSettled = 0.0;
            } else {
                $pay = array_key_exists('amount', $data) && $data['amount'] !== null
                    ? round((float) $data['amount'], 2)
                    : round($loanAmount - $already, 2); // settled=true: the rest
                $left = round($loanAmount - $already, 2);
                if ($left <= 0.009) {
                    return response()->json(['message' => 'This loan is already fully settled.'], 422);
                }
                if ($pay <= 0) {
                    return response()->json(['message' => 'Enter the amount settled.'], 422);
                }
                if ($pay > $left + 0.009) {
                    return response()->json(['message' => 'Only Rs. ' . number_format($left, 2) . ' of this loan is left to settle.'], 422);
                }
                $newSettled = round(min($loanAmount, $already + $pay), 2);
                if (!$hasSettled && $newSettled < $loanAmount - 0.009) {
                    return response()->json(['message' => 'Import database/sql/2026_12_29_income_expenses_settled_amount.sql first (needed for part settlements).'], 500);
                }
            }

            $full = $loanAmount > 0 && $newSettled >= $loanAmount - 0.009;
            $loan->status = $full ? 'settled' : null;
            if ($hasSettled) {
                $loan->settled_amount = $newSettled > 0 ? $newSettled : null;
            }
            $loan->save();

            return response()->json([
                'id' => $loan->id,
                'status' => $loan->status,
                'settled_amount' => $newSettled,
                'remaining' => round(max(0, $loanAmount - $newSettled), 2),
                'fully_settled' => $full,
            ]);
        });
    }

    /**
     * Settle a farmer's loans from a supplier bill (Supplier Report print). The amount is spread
     * over the farmer's open loan records, oldest first, on the same records (settled_amount /
     * status 'settled'), so the Loan Management Board shows them settled. No new record is added.
     * POST /farmers/{supplierCode}/settle-loans { amount }
     */
    public function settleFarmerLoans(Request $request, $supplierCode): JsonResponse
    {
        $data = $request->validate(['amount' => 'required|numeric|gt:0']);
        $schema = \Illuminate\Support\Facades\Schema::class;
        if (!$schema::hasColumn('income_expenses', 'status')) {
            return response()->json(['message' => 'The income_expenses table has no status column.'], 500);
        }
        $hasSettled = $schema::hasColumn('income_expenses', 'settled_amount');
        $pay = round((float) $data['amount'], 2);

        return \Illuminate\Support\Facades\DB::transaction(function () use ($supplierCode, $pay, $hasSettled) {
            $loans = IncomeExpenses::where('supplier_code', $supplierCode)
                ->where('loan_type', 'farmer_old')
                ->where(function ($q) {
                    $q->whereNull('status')->orWhereNotIn('status', ['return', 'settled']);
                })
                ->orderBy('Date')->orderBy('id')
                ->lockForUpdate()
                ->get();

            $open = $loans->map(fn ($l) => [$l, round(abs((float) $l->amount) - $this->settledSoFar($l, $hasSettled), 2)])
                ->filter(fn ($x) => $x[1] > 0.009)->values();
            $left = round($open->sum(fn ($x) => $x[1]), 2);
            if ($left <= 0.009) {
                return response()->json(['message' => 'This supplier has no loan left to settle.'], 422);
            }
            if ($pay > $left + 0.009) {
                return response()->json(['message' => 'Only Rs. ' . number_format($left, 2) . ' of the loan is left to settle.'], 422);
            }

            $rest = $pay;
            $updated = [];
            foreach ($open as [$loan, $loanLeft]) {
                if ($rest <= 0.009) break;
                $part = round(min($rest, $loanLeft), 2);
                $loanAmount = round(abs((float) $loan->amount), 2);
                $newSettled = round(min($loanAmount, $this->settledSoFar($loan, $hasSettled) + $part), 2);
                $full = $newSettled >= $loanAmount - 0.009;
                if (!$hasSettled && !$full) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                        'message' => 'Import database/sql/2026_12_29_income_expenses_settled_amount.sql first (needed for part settlements).',
                    ], 500));
                }
                $loan->status = $full ? 'settled' : null;
                if ($hasSettled) {
                    $loan->settled_amount = $newSettled;
                }
                $loan->save();
                $updated[] = ['id' => $loan->id, 'settled_amount' => $newSettled, 'fully_settled' => $full];
                $rest = round($rest - $part, 2);
            }

            return response()->json([
                'settled' => $pay,
                'remaining' => round(max(0, $left - $pay), 2),
                'loans' => $updated,
            ]);
        });
    }

    /** How much of a farmer loan is settled so far (a record marked 'settled' is settled in full). */
    private function settledSoFar($loan, bool $hasSettled): float
    {
        $loanAmount = round(abs((float) $loan->amount), 2);
        if ($loan->status === 'settled') {
            return $loanAmount;
        }
        return $hasSettled ? round(min($loanAmount, (float) ($loan->settled_amount ?? 0)), 2) : 0.0;
    }

    public function getFarmerTotalLoanAmount($supplierCode): JsonResponse
    {
        // A farmer loan counts only with what is not settled yet (Settle button: settled_amount)
        $oldExpr = \Illuminate\Support\Facades\Schema::hasColumn('income_expenses', 'settled_amount')
            ? 'amount - COALESCE(settled_amount, 0)'
            : 'amount';
        $totals = IncomeExpenses::where('supplier_code', $supplierCode)
            ->where(function ($q) {
                // Returned cheques and loans fully settled (Settle button) do not count
                $q->whereNull('status')
                    ->orWhereNotIn('status', ['return', 'settled']);
            })
            ->selectRaw("
                SUM(CASE WHEN loan_type = 'farmer_today' THEN amount ELSE 0 END) AS today_sum,
                SUM(CASE WHEN loan_type = 'farmer_old' THEN $oldExpr ELSE 0 END) AS old_sum
            ")
            ->first();

        $todaySum = (float) ($totals->today_sum ?? 0);
        $oldSum = (float) ($totals->old_sum ?? 0);

        return response()->json([
            'old_sum' => $oldSum,
            'today_sum' => $todaySum,
            'total_amount' => $todaySum + $oldSum,
        ]);
    }

    // NEW: Get GRN Entry by Code for returns autofill.
    public function getGrnEntry($code)
    {
        $grnEntry = GrnEntry::where('code', $code)->first();
        if ($grnEntry) {
            return response()->json(['item_code' => $grnEntry->item_code]);
        }
        return response()->json(['item_code' => ''], 404);
    }

    // NEW: Get all Bill Nos.
    public function getAllBillNos()
    {
        $billNos = Sale::distinct()->pluck('bill_no');
        return response()->json($billNos);
    }
   
    public function update(Request $request, $id):JsonResponse
    {
        // Base validation rules
        $rules = [
            'loan_type' => 'required|string|in:old,today,farmer_old,farmer_today,ingoing,outgoing,grn_damage',
            'settling_way' => 'nullable|string|in:cash,cheque',
            'customer_id' => 'nullable|exists:customers,id',
            'customer_short_name' => 'nullable|string|max:255',
            'supplier_code' => 'nullable|string|max:255',
            'amount' => 'nullable|numeric|min:0',
            'description' => 'required|string|max:255',
            'bill_no' => 'nullable|string|max:255',
            'cheque_no' => 'nullable|string|max:255',
            'bank' => 'nullable|string|max:255',
            'cheque_date' => 'nullable|date',
            'wasted_code' => 'nullable|string',
            'wasted_packs' => 'nullable|numeric',
            'wasted_weight' => 'nullable|numeric',
        ];

        // Conditional validation (adjusting rules for required fields)
        if (in_array($request->input('loan_type'), ['ingoing', 'outgoing'])) {
            $rules['amount'] = 'required|numeric';
            $rules['customer_id'] = 'nullable';
        } elseif ($request->input('loan_type') === 'grn_damage') {
            $rules['amount'] = 'nullable';
            $rules['wasted_code'] = 'required|string';
            $rules['wasted_packs'] = 'required|numeric';
            $rules['wasted_weight'] = 'required|numeric';
            $rules['description'] = 'nullable|string|max:255';
        } elseif (in_array($request->input('loan_type'), ['farmer_old', 'farmer_today'])) {
            $rules['amount'] = 'required|numeric';
            $rules['supplier_code'] = 'required|string|max:255';
        } else {
            $rules['amount'] = 'required|numeric';
            $rules['customer_id'] = 'nullable|required_without:customer_short_name|exists:customers,id';
            $rules['customer_short_name'] = 'nullable|required_without:customer_id|string|max:255';
        }

        try {
            $validated = $request->validate($rules);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        }

        // Find the IncomeExpense record
        $incomeExpense = IncomeExpenses::findOrFail($id); // Ensure correct namespace/model

        // Try to get related loan if exists
        $loan = $incomeExpense->loan_id ? CustomersLoan::find($incomeExpense->loan_id) : null; // Ensure correct namespace/model

        [$customerId, $customerShortName] = $this->resolveCustomer($validated);

        // --- Update IncomeExpenses (Primary Record) ---
        $incomeExpense->loan_type = $validated['loan_type'];
        $incomeExpense->customer_id = $customerId;
        $incomeExpense->description = $validated['description'] ?? 'N/A';
        $incomeExpense->bill_no = $validated['bill_no'] ?? null;
        $incomeExpense->cheque_no = $validated['cheque_no'] ?? null;
        $incomeExpense->bank = $validated['bank'] ?? null;
        $incomeExpense->cheque_date = $validated['cheque_date'] ?? null;
        $incomeExpense->settling_way = $validated['settling_way'] ?? 'cash';
        $incomeExpense->customer_short_name = $customerShortName;
        $incomeExpense->supplier_code = $this->resolveFarmerCode($validated, $validated['loan_type']);
        $incomeExpense->ip_address = $request->ip();

        if (in_array($validated['loan_type'], ['ingoing', 'old', 'farmer_old'])) {
            $incomeExpense->amount = $validated['amount'];
            $incomeExpense->type = 'income';
        } elseif (in_array($validated['loan_type'], ['outgoing', 'today', 'farmer_today'])) {
            $incomeExpense->amount = -$validated['amount'];
            $incomeExpense->type = 'expense';
        } elseif ($validated['loan_type'] === 'grn_damage') {
            // For simplicity, we assume a zero-value entry for tracking GRN changes
            $incomeExpense->amount = 0;
            $incomeExpense->type = 'expense';
            $incomeExpense->description = $validated['description'] ?? ("GRN Damage: " . $validated['wasted_code']);
        }

        $incomeExpense->save();

        // --- Update CustomersLoan (Secondary Record, if linked) ---
        if ($loan && !in_array($validated['loan_type'], ['old', 'today'])) {
            // No longer a customer loan (e.g. changed to a farmer loan): drop the customer loan copy
            $loan->delete();
            $incomeExpense->loan_id = null;
            $incomeExpense->save();
        } elseif ($loan) {
            // Apply the same updates to the CustomersLoan record
            $loan->fill($incomeExpense->getAttributes());
            $loan->amount = abs($validated['amount']);
            $loan->save();
        }

        return response()->json([], 201);
    }
    public function loanReportResults(Request $request)
{
    $query = CustomersLoan::query();

    if ($request->filled('customer_short_name')) {
        $query->where('customer_short_name', $request->customer_short_name);
    }

    if ($request->filled('start_date') && $request->filled('end_date')) {
        $query->whereBetween('Date', [$request->start_date, $request->end_date]);
    }

    $loans = $query->orderBy('Date', 'asc')->get();

    // Return JSON instead of a View
    return response()->json([
        'loans' => $loans,
        'companyName' => Setting::value('CompanyName') ?? 'Default Company',
        'settingDate' => \App\Models\Setting::value('value') ?? now()->toDateString()
    ]);
}
public function getLoanReportData(Request $request)
    {
        $query = CustomersLoan::query();

        // 1. Filter by Customer
        if ($request->filled('customer_short_name')) {
            $query->where('customer_short_name', $request->customer_short_name);
        }

        // 2. Filter by Date Range
        if ($request->filled('start_date') && $request->filled('end_date')) {
            $query->whereBetween('Date', [$request->start_date, $request->end_date]);
        }

        $loans = $query->orderBy('Date', 'asc')->get();

        // 3. Get Metadata
        $companyName = Setting::where('key', 'CompanyName')->value('value') ?? 'සමාගමේ නම';
        $settingDate = Setting::where('key', 'Date')->value('value') ?? now()->toDateString();

        return response()->json([
            'loans' => $loans,
            'companyName' => $companyName,
            'reportDate' => Carbon::parse($settingDate)->format('Y-m-d'),
        ]);
    }
}