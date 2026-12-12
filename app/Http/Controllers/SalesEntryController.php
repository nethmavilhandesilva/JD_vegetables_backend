<?php

namespace App\Http\Controllers;

use App\Services\DailyReport;
use App\Models\GrnEntry;
use App\Models\Supplier;
use App\Models\Sale;
use App\Models\Item;
use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log; // Make sure Log is imported
use App\Models\Salesadjustment;
use App\Models\SalesHistory;
use Carbon\Carbon;
use App\Models\Setting;
use App\Models\CustomersLoan;
use Illuminate\Http\JsonResponse;
use App\Models\Commission;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;
use Twilio\Rest\Client;
use TextLK\SMS\TextLKSMSMessage;
/* 
    SalesEntryController handles CRUD operations for sales entries,
    including complex logic for commission calculation, price updates,
    and maintaining sales adjustment history.
*/
class SalesEntryController extends Controller
{
    /**
     * Today's sales for the Sales Entry screen (the sales table only holds the open day).
     *
     * The screen polls this every few seconds. It sends back the `version` it already has;
     * when nothing changed the response is just {unchanged: true}, so polling stays cheap.
     * Each sale is sent once (the old printed/unprinted copies and the unused customer
     * relation tripled the payload), and nothing is written to the log per request.
     */
    /**
     * Records of one earlier day from sales_histories (Sales Entry date filter, read only).
     * GET /sales/history?date=YYYY-MM-DD
     */
    public function historyByDate(Request $request): JsonResponse
    {
        $data = $request->validate(['date' => 'required|date_format:Y-m-d']);
        try {
            $currentUser = auth()->user();
            $query = \App\Models\SalesHistory::query()->whereRaw('DATE(`Date`) = ?', [$data['date']]);
            if ($currentUser && $currentUser->role === 'User' && \Illuminate\Support\Facades\Schema::hasColumn('sales_histories', 'UniqueCode')) {
                $query->where('UniqueCode', $currentUser->user_id);
            }
            return response()->json(['date' => $data['date'], 'sales' => $query->orderBy('id')->get()]);
        } catch (\Throwable $e) {
            Log::error('SalesEntryController@historyByDate FAILED', ['message' => $e->getMessage()]);
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    /**
     * Earlier days that still have unprinted bills, for the red days of the date filter.
     * GET /sales/unprinted-dates?type=customer|supplier. Counts what the Unprinted side list shows:
     * customers on Billing (a User only their own records), suppliers on Supplier Bills.
     */
    public function unprintedDates(Request $request): JsonResponse
    {
        $type = $request->validate(['type' => 'required|in:customer,supplier'])['type'];
        $query = DB::table('sales_histories')->whereNotNull('Date');
        if ($type === 'supplier') {
            $query->whereNotNull('supplier_code')
                ->where(fn ($q) => $q->whereNull('supplier_bill_printed')->orWhere('supplier_bill_printed', 'N'));
        } else {
            $query->where(fn ($q) => $q->whereNull('bill_printed')->orWhere('bill_printed', '<>', 'Y'));
            $user = auth()->user();
            if ($user && $user->role === 'User' && Schema::hasColumn('sales_histories', 'UniqueCode')) {
                $query->where('UniqueCode', $user->user_id);
            }
        }
        $dates = $query->selectRaw("substr(`Date`, 1, 10) AS d, COUNT(DISTINCT {$type}_code) AS bills")
            ->groupBy('d')->orderBy('d')->get()
            ->filter(fn ($r) => $r->bills > 0)
            ->map(fn ($r) => ['date' => $r->d, 'bills' => (int) $r->bills])->values();

        return response()->json(['dates' => $dates]);
    }

    public function index(Request $request): JsonResponse
    {
        try {
            $currentUser = auth()->user();

            if (!$currentUser) {
                return response()->json(['error' => 'Unauthorized'], 401);
            }

            $query = Sale::query();

            // 🔐 Apply filter ONLY for role = User
            if ($currentUser->role === 'User') {
                $query->where('UniqueCode', $currentUser->user_id);
            }

            // Version = row count + highest id + latest change. Inserts, edits and deletes
            // all move it. For a few seconds after any change the full list is always sent,
            // so two edits inside the same second are never missed.
            $stats = (clone $query)
                ->selectRaw('COUNT(*) AS cnt, COALESCE(MAX(id), 0) AS max_id, MAX(updated_at) AS last_change')
                ->first();
            $version = $stats->cnt . '-' . $stats->max_id . '-' . ($stats->last_change ?? '0');

            $recentlyChanged = $stats->last_change
                && Carbon::parse($stats->last_change)->greaterThan(now()->subSeconds(3));

            if (!$recentlyChanged && $request->query('version') === $version) {
                return response()->json(['unchanged' => true, 'version' => $version]);
            }

            return response()->json([
                'sales' => $query->orderBy('id')->get(),
                'version' => $version,
            ]);

        } catch (\Exception $e) {
            Log::error('SalesEntryController@index FAILED', [
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'error' => 'Failed to fetch sales data.'
            ], 500);
        }
    }
    public function create()
    {
        $suppliers = Supplier::all();
        $items = GrnEntry::select('item_name', 'item_code', 'code')
            ->where('is_hidden', 0) // Add the condition here
            ->distinct()
            ->get();
        $entries = GrnEntry::where('is_hidden', 0)->get();

        // Fetch all items with pack_cost to create a lookup array
        $itemsWithPackCost = Item::select('no', 'pack_due')->get();
        $itemPackCosts = [];
        foreach ($itemsWithPackCost as $item) {
            $itemPackCosts[$item->no] = $item->pack_due;
        }

        // Fetch ALL sales records to display
        $sales = Sale::where('Processed', 'N')->get();

        // Add pack_cost to each sale
        foreach ($sales as $sale) {
            $sale->pack_due = $itemPackCosts[$sale->item_code] ?? 0;
        }

        $customers = Customer::all();
        $totalSum = $sales->sum('total'); // Sum will now be for all displayed sales

        $unprocessedSales = Sale::whereIn('Processed', ['Y', 'N']) // Include both processed and unprocessed
            ->get();

        // Add pack_cost to each unprocessed sale
        foreach ($unprocessedSales as $sale) {
            $sale->pack_due = $itemPackCosts[$sale->item_code] ?? 0;
        }

        $salesPrinted = Sale::where('bill_printed', 'Y')
            ->orderBy('created_at', 'desc')
            ->orderBy('bill_no') // Or ->orderBy('created_at') for chronological order
            ->get()
            ->groupBy('customer_code');

        // Add pack_cost to each printed sale
        foreach ($salesPrinted as $customerSales) {
            foreach ($customerSales as $sale) {
                $sale->pack_due = $itemPackCosts[$sale->item_code] ?? 0;
            }
        }

        $totalUnprocessedSum = $unprocessedSales->sum('total');

        $salesNotPrinted = Sale::where('bill_printed', 'N')
            ->orderBy('customer_code')
            ->get()
            ->groupBy('customer_code');

        // Add pack_cost to each not printed sale
        foreach ($salesNotPrinted as $customerSales) {
            foreach ($customerSales as $sale) {
                $sale->pack_due = $itemPackCosts[$sale->item_code] ?? 0;
            }
        }

        $billDate = Setting::value('value');

        // Calculate total for unprocessed sales
        $totalUnprintedSum = Sale::where('bill_printed', 'N')->sum('total');

        $lastDayStartedSetting = Setting::where('key', 'last_day_started_date')->first();
        $lastDayStartedDate = $lastDayStartedSetting ? Carbon::parse($lastDayStartedSetting->value) : null;

        $nextDay = $lastDayStartedDate ? $lastDayStartedDate->addDay() : Carbon::now();

        $codes = Sale::select('code')
            ->distinct()
            ->orderBy('code')
            ->get();

        // Create salesArray with pack_cost for JavaScript
        $salesArray = Sale::all();
        foreach ($salesArray as $sale) {
            $sale->pack_due = $itemPackCosts[$sale->item_code] ?? 0;
        }

        return view('dashboard', compact(
            'suppliers',
            'items',
            'entries',
            'sales',
            'customers',
            'totalSum',
            'unprocessedSales',
            'salesPrinted',
            'totalUnprocessedSum',
            'salesNotPrinted',
            'totalUnprintedSum',
            'nextDay',
            'codes',
            'billDate',
            'salesArray',
            'itemsWithPackCost'
        ));
    }
    public function store(Request $request)
    {
        $validated = $request->validate([
            'supplier_code' => 'required|string|max:255',
            'customer_code' => 'required|string|max:255',
            'customer_name' => 'nullable|string|max:255',
            'item_code' => 'required|string|exists:items,no',
            'item_name' => 'required|string|max:255',
            'weight' => 'required|numeric',
            'price_per_kg' => 'required|numeric',
            'pack_due' => 'nullable|numeric',
            'total' => 'required|numeric',
            'packs' => 'required|numeric',
            'given_amount' => 'nullable|numeric',
            'bill_no' => 'nullable|string|max:255',
            'bill_printed' => 'nullable|string|in:N,Y',
            'kuliya' => 'nullable|numeric',  // ← ADD THIS LINE
            // Credit (Y) or Cash (N) bill, chosen with the Credit / Cash buttons on Sales Entry
            'credit_transaction' => 'nullable|string|in:Y,N',
        ]);

        try {
            DB::beginTransaction();

            $item = Item::where('no', $validated['item_code'])->first();
            if (!$item) {
                return response()->json(['error' => 'Item not found.'], 422);
            }

            // --- CALCULATION LOGIC ---
            $bagWeightPerUnit = (float) ($item->bag_real_price ?? 0);
            $numPacks = (int) $validated['packs'];
            $pricePerKg = (float) $validated['price_per_kg'];

            $totalBagWeight = $bagWeightPerUnit * $numPacks;
            $incomingNetWeight = (float) $validated['weight'] - $totalBagWeight;
            $recalculatedIncomingTotal = $incomingNetWeight * $pricePerKg;

            // --- KULIYA CALCULATION (USE CUSTOM VALUE IF PROVIDED) ---
            $kuliya = $request->filled('kuliya')
                ? (float) $validated['kuliya']
                : $this->calculateKuliya($numPacks);

            $billPrinted = $validated['bill_printed'] ?? null;

            $currentEntry = [
                'time' => now('Asia/Colombo')->format('h:i A'),
                'weight' => (float) $validated['weight'],
                'packs' => $numPacks
            ];

            // Every entry is saved as its own record. Entries with the same customer, item and
            // supplier at price 0 used to be added onto one record; they now stay separate so
            // the customer and supplier bills list each one.

            // ---------- COMMISSION & PROFIT ----------
            $commissionAmount = 0.00;

            $commissionAmount = $this->findCommissionAmount($validated['item_code'], $validated['supplier_code'], $pricePerKg);

            $customerPackCost = $item->pack_cost ?? 0;
            $customerPackLabour = $item->pack_due ?? 0;

            $supplierPricePerKg = abs($pricePerKg - $commissionAmount);

            $supplierTotal = $incomingNetWeight * $supplierPricePerKg;
            $profit = $recalculatedIncomingTotal - $supplierTotal;

            $settingDate = Setting::value('value') ?? now()->toDateString();

            // ---------- CREATE NEW SALE ----------
            $sale = Sale::create([
                'supplier_code' => $validated['supplier_code'],
                'customer_code' => strtoupper($validated['customer_code']),
                'customer_name' => $validated['customer_name'],
                'item_code' => $validated['item_code'],
                'item_name' => $validated['item_name'],
                'weight' => $incomingNetWeight,
                'price_per_kg' => $pricePerKg,
                'pack_due' => $validated['pack_due'] ?? 0,
                'total' => $recalculatedIncomingTotal,
                'packs' => $numPacks,
                'CustomerPackCost' => $customerPackCost,
                'CustomerPackLabour' => $customerPackLabour,
                'SupplierWeight' => $incomingNetWeight,
                'SupplierPricePerKg' => $supplierPricePerKg,
                'SupplierTotal' => $supplierTotal,
                'SupplierPackCost' => $customerPackCost,
                'SupplierPackLabour' => $customerPackLabour,
                'profit' => $profit,
                'breakdown_history' => [$currentEntry],
                'Processed' => 'N',
                'CustomerBillEnteredOn' => now(),
                'UniqueCode' => auth()->user()->user_id,
                'Date' => $settingDate,
                'ip_address' => $request->ip(),
                'given_amount' => $validated['given_amount'],
                'bill_printed' => $billPrinted,
                'bill_no' => $validated['bill_no'] ?? null,
                'commission_amount' => $commissionAmount,
                'bag_real_weight' => $bagWeightPerUnit,
                'Kuliya' => $kuliya,
                'credit_transaction' => $validated['credit_transaction'] ?? null,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'New record created with updated total',
                'data' => $sale->fresh()
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Sales Entry Failed: ' . $e->getMessage());

            return response()->json([
                'error' => 'Failed: ' . $e->getMessage()
            ], 422);
        }
    }
    public function markAllAsProcessed(Request $request)
    {
        try {
            DB::beginTransaction();

            Sale::where('Processed', 'N')->update([
                'Processed' => 'Y',
                'bill_printed' => DB::raw("IFNULL(bill_printed, 'N')") // Set to 'N' only if currently NULL
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'All sales with Processed = N are now marked as processed, and NULL bill_printed values set to N.'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            \Log::error('Error marking all sales as processed: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to mark sales as processed: ' . $e->getMessage()
            ], 500);
        }
    }

    public function markAsPrinted(Request $request)
    {
        Log::info('markAsPrinted Request Data:', $request->all());

        $salesIds = $request->input('sales_ids');
        if (empty($salesIds)) {
            return response()->json(['status' => 'error', 'message' => 'No sales IDs provided.'], 400);
        }

        // defer_sms: the page prints first and then calls confirm-print (send SMS) or
        // cancel-print (put the bill back to unprinted). Without it: old behaviour.
        $deferSms = $request->boolean('defer_sms');

        // Credit (Y) / Cash (N) chosen on Sales Entry: the whole bill gets it when printed
        $creditFlag = in_array($request->input('credit_transaction'), ['Y', 'N'], true)
            ? $request->input('credit_transaction')
            : null;

        try {

            // 1. ✅ HANDLE BILL NUMBER GENERATION
            $existingBillNo = Sale::whereIn('id', $salesIds)
                ->where('processed', 'Y')
                ->whereNotNull('bill_no')
                ->first()?->bill_no;

            $isNewBillNo = !$existingBillNo;
            $billNoToUse = $existingBillNo ?: $this->generateNewBillNumber();

            $salesRecords = null;
            $previousState = [];

            // 2. ✅ UPDATE SALES RECORDS IN TRANSACTION
            DB::transaction(function () use ($salesIds, $billNoToUse, $creditFlag, &$salesRecords, &$previousState) {

                $salesRecords = Sale::whereIn('id', $salesIds)->get();

                foreach ($salesRecords as $sale) {

                    // Remember the state before printing so a cancelled print can be undone
                    $previousState[] = [
                        'id' => $sale->id,
                        'bill_printed' => $sale->bill_printed,
                        // The column is "Processed"; read it whichever way the attribute is keyed
                        'processed' => $sale->getAttribute('Processed') ?? $sale->getAttribute('processed'),
                        'bill_no' => $sale->bill_no,
                        'FirstTimeBillPrintedOn' => $sale->FirstTimeBillPrintedOn,
                        // The column is "BillReprintAfterchanges" (lower-case c)
                        'BillReprintAfterChanges' => $sale->getAttribute('BillReprintAfterchanges') ?? $sale->getAttribute('BillReprintAfterChanges'),
                        'credit_transaction' => $sale->credit_transaction,
                    ];

                    if ($sale->bill_printed === 'Y') {
                        $sale->BillReprintAfterChanges = now();
                    }

                    $sale->bill_printed = 'Y';
                    $sale->processed = 'Y';
                    $sale->bill_no = $billNoToUse;
                    $sale->FirstTimeBillPrintedOn = $sale->FirstTimeBillPrintedOn ?? now();
                    if ($creditFlag) {
                        $sale->credit_transaction = $creditFlag;
                    }
                    $sale->save();
                }
            });

            // ✅ FIX: Prepare sales data from actual database records, NOT from request
            $formattedSalesData = [];
            foreach ($salesRecords as $sale) {
                $formattedSalesData[] = [
                    'id' => $sale->id,
                    'item_name' => $sale->item_name,
                    'item_code' => $sale->item_code,
                    'weight' => (float) $sale->weight,
                    'price_per_kg' => (float) $sale->price_per_kg,
                    'packs' => (int) $sale->packs,
                    'supplier_code' => $sale->supplier_code,
                    'customer_code' => $sale->customer_code,
                    'total' => (float) $sale->total,
                    'SupplierTotal' => (float) $sale->SupplierTotal,
                    'SupplierPricePerKg' => (float) $sale->SupplierPricePerKg,
                    'CustomerPackCost' => (float) ($sale->CustomerPackCost ?? 0),
                    'Kuliya' => (float) ($sale->Kuliya ?? 0),
                    'commission_amount' => (float) ($sale->commission_amount ?? 0),
                    // Working date of the sale, printed on the bill the customer opens from the link
                    'Date' => $sale->Date ? substr((string) $sale->Date, 0, 10) : null,
                ];
            }

            // 3. ✅ CREATE PUBLIC BILL LINK WITH ACTUAL SALES DATA
            $token = Str::random(40);
            $baseUrl = env('APP_FRONTEND_URL', 'https://goviraju.lk/DBS_30500/');
            $publicUrl = rtrim($baseUrl, '/') . "/view-bill/" . $token;

            DB::table('bill_links')->insert([
                'token' => $token,
                'bill_no' => $billNoToUse,
                'sales_data' => json_encode($formattedSalesData), // ✅ FIXED: Using actual data from DB
                'loan_amount' => $request->loan_amount ?? 0,
                'customer_name' => $request->customer_name,
                'created_at' => now(),
                'updated_at' => now()
            ]);

            // 4. ✅ RESOLVE TELEPHONE NUMBER
            $customerCode = $request->customer_code
                ?? $request->customer_name
                ?? ($salesRecords->first()->customer_code ?? null);

            $smsContext = [
                'sales_ids' => $salesIds,
                'bill_no' => $billNoToUse,
                'public_url' => $publicUrl,
                'telephone_no' => $request->telephone_no,
                'customer_code' => $customerCode,
            ];

            if ($deferSms) {
                // Kept for 1 hour: enough for the print dialog + the "did it print?" answer
                Cache::put("sales-print:{$token}", [
                    'previous' => $previousState,
                    'bill_no' => $billNoToUse,
                    'is_new_bill_no' => $isNewBillNo,
                    'sms' => $smsContext,
                ], now()->addHour());

                return response()->json([
                    'status' => 'success',
                    'message' => 'Sales marked as printed; waiting for print confirmation.',
                    'bill_no' => $billNoToUse,
                    'bill_link' => $publicUrl,
                    'print_token' => $token,
                ]);
            }

            // 5. ✅ SEND SMS VIA TEXT.LK
            $this->sendCustomerBillSms($smsContext);

            return response()->json([
                'status' => 'success',
                'message' => 'Sales processed and SMS sent via Text.lk!',
                'bill_no' => $billNoToUse,
                'bill_link' => $publicUrl
            ]);

        } catch (\Exception $e) {

            Log::error('markAsPrinted Failed:', ['error' => $e->getMessage()]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update records.'
            ], 500);
        }
    }

    /**
     * The bill printed (user answered "yes" after the print dialog): send the SMS.
     */
    public function confirmPrint(Request $request)
    {
        $request->validate(['print_token' => 'required|string']);

        $pending = Cache::pull("sales-print:{$request->print_token}");
        if (!$pending) {
            return response()->json(['status' => 'error', 'message' => 'Print request not found or expired.'], 404);
        }

        $this->sendCustomerBillSms($pending['sms']);

        return response()->json(['status' => 'success', 'bill_no' => $pending['bill_no']]);
    }

    /**
     * The bill did not print (user answered "no"): put the records back in the
     * unprinted section, remove the bill link, and free the bill number if possible.
     * Bills that were already printed before (reprints) keep their printed state.
     */
    public function cancelPrint(Request $request)
    {
        $request->validate(['print_token' => 'required|string']);

        $pending = Cache::get("sales-print:{$request->print_token}");
        if (!$pending) {
            return response()->json(['status' => 'error', 'message' => 'Print request not found or expired.'], 404);
        }

        DB::transaction(function () use ($pending, $request) {
            foreach ($pending['previous'] as $prev) {
                $sale = Sale::find($prev['id']);
                if (!$sale) {
                    continue;
                }

                $wasPrinted = $prev['bill_printed'] === 'Y';
                $sale->bill_printed = $wasPrinted ? 'Y' : 'N'; // new or unprinted -> unprinted section
                $sale->processed = $wasPrinted ? ($prev['processed'] ?? 'Y') : 'Y';
                $sale->bill_no = $prev['bill_no'];
                $sale->FirstTimeBillPrintedOn = $prev['FirstTimeBillPrintedOn'];
                $sale->BillReprintAfterChanges = $prev['BillReprintAfterChanges'];
                if (array_key_exists('credit_transaction', $prev)) {
                    $sale->credit_transaction = $prev['credit_transaction'];
                }
                $sale->save();
            }

            DB::table('bill_links')->where('token', $request->print_token)->delete();

            // Give the bill number back if nothing has used a later number since
            if ($pending['is_new_bill_no']) {
                $counter = \App\Models\BillNumber::lockForUpdate()->first();
                if ($counter && (string) $counter->last_bill_no === (string) $pending['bill_no']) {
                    $counter->last_bill_no -= 1;
                    $counter->save();
                }
            }
        });

        Cache::forget("sales-print:{$request->print_token}");

        return response()->json(['status' => 'success', 'message' => 'Bill moved back to unprinted.']);
    }

    /**
     * Customer bill SMS (Text.lk) with item summary, bill total and public bill link.
     */
    private function sendCustomerBillSms(array $context): void
    {
        $salesIds = $context['sales_ids'];
        $billNoToUse = $context['bill_no'];
        $publicUrl = $context['public_url'];
        $customerCode = $context['customer_code'];

        // ✅ RESOLVE TELEPHONE NUMBER
        $to = $context['telephone_no'];

        if (empty($to) && !empty($customerCode)) {

            $customer = Customer::where('short_name', $customerCode)->first();

            if ($customer) {
                $to = $customer->telephone_no;
            }
        }

        if (empty($to)) {
            return;
        }

        if (empty(env('TEXTLK_API_KEY'))) {
            Log::warning("Text.lk API key not set in .env, customer bill SMS not sent", ['bill_no' => $billNoToUse]);
            return;
        }

        // ✅ GENERATE ITEM SUMMARY + BILL FINAL TOTAL
        $itemsForSummary = Sale::whereIn('id', $salesIds)->get();

        // ✅ Bill Final Total (total + CustomerPackCost)
        $billFinalTotal = $itemsForSummary->sum(function ($item) {
            return (float) $item->total + (float) $item->CustomerPackCost;
        });

        // ✅ Group summary
        $summaryString = $itemsForSummary->groupBy('item_code')->map(function ($group) {

            $itemName = $group->first()->item_name;
            $itemCode = $group->first()->item_code;
            $totalWeight = $group->sum('weight');
            $totalPacks = $group->sum('packs');

            return "{$itemName}({$itemCode})={$totalWeight}/{$totalPacks}";
        })->implode("\n");

        // ✅ SEND SMS VIA TEXT.LK
        try {

            // ✅ Clean number: remove +, spaces, dashes
            $to = preg_replace('/[^0-9]/', '', $to);

            // ✅ Convert 07XXXXXXXX -> 947XXXXXXXX
            if (str_starts_with($to, '0')) {
                $to = '94' . substr($to, 1);
            }

            // ✅ UPDATED MESSAGE BODY WITH BILL FINAL TOTAL
            $messageBody =
                "Customer Bill,\n" .
                "Hello {$customerCode},\n" .
                "Bill #{$billNoToUse} Summary:\n" .
                "{$summaryString}\n" .
                "Bill Final Total: " . number_format($billFinalTotal, 2) . "\n" .
                "View: {$publicUrl}";

            $textLKSMS = new TextLKSMSMessage();

            $result = $textLKSMS->recipient($to)
                ->message($messageBody)
                ->senderId(env('TEXTLK_SENDER_ID', 'TextLKDemo'))
                ->apiKey(env('TEXTLK_API_KEY'))
                ->send();

            if ($result) {
                Log::info("Text.lk SMS sent successfully to: " . $to);
            } else {
                Log::error("Text.lk SMS failed to send to: " . $to);
            }

        } catch (\Exception $e) {

            Log::error("=== TEXT.LK SMS SENDING FAILED ===");
            Log::error("Target Number: " . $to);
            Log::error("Error Message: " . $e->getMessage());
            Log::error("=================================");
        }
    }

    private function generateNewBillNumber()
    {
        return \DB::transaction(function () {
            $bill = \App\Models\BillNumber::lockForUpdate()->first();
            if (!$bill) {
                $bill = \App\Models\BillNumber::create(['last_bill_no' => 999]);
            }
            $bill->last_bill_no += 1;
            $bill->save();
            return $bill->last_bill_no;
        });
    }

    public function update(Request $request, Sale $sale)
    {
        // --- 1. Validation ---
        $validatedData = $request->validate([
            'customer_code' => 'required|string|max:255',
            'customer_name' => 'nullable|string|max:255',
            'supplier_code' => 'nullable|string|max:255',
            'item_code' => 'required|string|max:255',
            'item_name' => 'required|string|max:255',
            'weight' => 'required|numeric|min:0',
            'price_per_kg' => 'required|numeric|min:0',
            'pack_due' => 'nullable|numeric|min:0',
            'total' => 'required|numeric|min:0',
            'packs' => 'required|integer|min:0',
            'given_amount' => 'nullable|numeric|min:0',
            'bill_no' => 'nullable|string|max:255',
            'bill_printed' => 'nullable|string|in:N,Y',
            'update_related_price' => 'nullable|boolean',
            'kuliya' => 'nullable|numeric',  // ← ADD THIS LINE
            // Sales Entry shows separate entries of the same item/supplier/price as one row.
            // Editing that row updates every entry; only the first one sends the admin SMS.
            'group_follow_up' => 'nullable|boolean',
        ]);

        DB::beginTransaction();
        $affectedSales = [];

        // ⭐ Capture original data BEFORE any updates
        $originalData = $sale->toArray();

        try {
            $settingDate = Setting::value('value');
            $formattedDate = \Carbon\Carbon::parse($settingDate)->format('Y-m-d');

            $newPricePerKg = $validatedData['price_per_kg'];
            $commissionAmount = 0.00;

            // --- 2. Fetch Fresh Item Data ---
            $item = Item::where('no', $validatedData['item_code'])->first();
            if (!$item) {
                throw new \Exception('Item not found for calculation.');
            }

            $newBagPrice = (float) ($item->pack_cost ?? 0);

            // --- 3. Commission Rule Logic ---
            $commissionAmount = $this->findCommissionAmount(
                $validatedData['item_code'],
                $validatedData['supplier_code'] ?? $sale->supplier_code,
                $newPricePerKg
            );

            // --- 4. Main Record Calculations ---
            $supplierPricePerKg = abs($newPricePerKg - $commissionAmount);
            $newSupplierTotal = $validatedData['weight'] * $supplierPricePerKg;
            $newTotal = ($validatedData['weight'] * $newPricePerKg) + ($validatedData['packs'] * $newBagPrice);
            $newProfit = $newTotal - $newSupplierTotal;

            // --- KULIYA CALCULATION ---
            $bagWeightPerUnit = (float) ($item->bag_real_price ?? 0);
            $totalBagWeight = $bagWeightPerUnit * $validatedData['packs'];
            $incomingNetWeight = $validatedData['weight'] - $totalBagWeight;

            $kuliya = $request->filled('kuliya')
                ? (float) $validatedData['kuliya']
                : $this->calculateKuliya($validatedData['packs']);

            // --- 5. Track Original for Adjustment Logs (Only if Printed) ---
            if ($originalData['bill_printed'] === 'Y') {
                Salesadjustment::create([
                    'customer_code' => $originalData['customer_code'],
                    'supplier_code' => $originalData['supplier_code'] ?? null,
                    'code' => $originalData['item_code'],
                    'item_code' => $originalData['item_code'],
                    'item_name' => $originalData['item_name'],
                    'weight' => $originalData['weight'],
                    'price_per_kg' => $originalData['price_per_kg'],
                    'pack_due' => $originalData['pack_due'] ?? 0,
                    'total' => $originalData['total'],
                    'packs' => $originalData['packs'],
                    'bill_no' => $originalData['bill_no'],
                    'user_id' => 'c11',
                    'type' => 'original',
                    'original_created_at' => \Carbon\Carbon::parse($sale->Date)
                        ->setTimeFrom(\Carbon\Carbon::parse($sale->created_at))
                        ->format('Y-m-d H:i:s'),
                    'original_updated_at' => $sale->updated_at,
                    'Date' => $formattedDate,
                ]);
            }

            // --- 6. Update Main Sale Record ---
            $sale->update([
                'customer_code' => $validatedData['customer_code'],
                'customer_name' => $validatedData['customer_name'] ?? $sale->customer_name,
                'code' => $validatedData['item_code'],
                'supplier_code' => $validatedData['supplier_code'] ?? $sale->supplier_code,
                'item_code' => $validatedData['item_code'],
                'item_name' => $validatedData['item_name'],
                'weight' => $validatedData['weight'],
                'SupplierWeight' => $validatedData['weight'],
                'packs' => $validatedData['packs'],
                'price_per_kg' => $newPricePerKg,
                'commission_amount' => $commissionAmount,
                'SupplierPricePerKg' => $supplierPricePerKg,
                'SupplierTotal' => $newSupplierTotal,
                'pack_due' => $newBagPrice,
                'CustomerPackLabour' => $newBagPrice,
                'CustomerPackCost' => $newBagPrice,
                'total' => $newTotal,
                'profit' => $newProfit,
                'given_amount' => $validatedData['given_amount'] ?? $sale->given_amount,
                'bill_no' => $validatedData['bill_no'] ?? $sale->bill_no,
                'bill_printed' => $validatedData['bill_printed'] ?? $sale->bill_printed,
                'Kuliya' => $kuliya,  // ← ADD THIS LINE
                'updated' => 'Y',
                'BillChangedOn' => now(),
            ]);

            // --- 7. Bulk Update Logic ---
            if ($request->input('update_related_price') === true) {
                $customerCode = $validatedData['customer_code'];
                $itemCode = $validatedData['item_code'];
                $supplierCode = $validatedData['supplier_code'] ?? $sale->supplier_code;

                $updateQuery = Sale::where('customer_code', $customerCode)
                    ->where('item_code', $itemCode)
                    ->where('supplier_code', $supplierCode)
                    ->where('id', '!=', $sale->id);

                if ($sale->bill_printed === 'Y' && $sale->bill_no) {
                    $updateQuery->where('bill_printed', 'Y')->where('bill_no', $sale->bill_no);
                } else {
                    $updateQuery->where(function ($query) {
                        $query->where('bill_printed', 'N')->orWhereNull('bill_printed');
                    });
                }

                $updateQuery->update([
                    'item_code' => $itemCode,
                    'item_name' => $validatedData['item_name'],
                    'price_per_kg' => $newPricePerKg,
                    'commission_amount' => $commissionAmount,
                    'SupplierPricePerKg' => $supplierPricePerKg,
                    'pack_due' => $newBagPrice,
                    'CustomerPackLabour' => $newBagPrice,
                    'CustomerPackCost' => $newBagPrice,
                    'Kuliya' => $kuliya,  // ← ADD THIS LINE
                    'total' => DB::raw("weight * $newPricePerKg + packs * $newBagPrice"),
                    'SupplierWeight' => DB::raw('weight'),
                    'SupplierTotal' => DB::raw("weight * $supplierPricePerKg"),
                    'profit' => DB::raw("(weight * $newPricePerKg + packs * $newBagPrice) - (weight * $supplierPricePerKg)"),
                    'updated' => 'Y',
                ]);

                $affectedSales = Sale::where('customer_code', $customerCode)
                    ->where('item_code', $itemCode)
                    ->where('supplier_code', $supplierCode);

                if ($sale->bill_printed === 'Y' && $sale->bill_no) {
                    $affectedSales->where('bill_printed', 'Y')->where('bill_no', $sale->bill_no);
                } else {
                    $affectedSales->where(function ($query) {
                        $query->where('bill_printed', 'N')->orWhereNull('bill_printed');
                    });
                }
                $affectedSales = $affectedSales->get();
            } else {
                $affectedSales = collect([$sale->fresh()]);
            }

            // --- 8. Finalize Adjustments & Stock ---
            $this->updateGrnRemainingStock($validatedData['item_code']);

            if ($originalData['bill_printed'] === 'Y') {
                $newData = $sale->fresh();
                Salesadjustment::create([
                    'customer_code' => $newData['customer_code'],
                    'supplier_code' => $newData['supplier_code'] ?? null,
                    'code' => $newData['item_code'],
                    'item_code' => $newData['item_code'],
                    'item_name' => $newData['item_name'],
                    'weight' => $newData['weight'],
                    'price_per_kg' => $newData['price_per_kg'],
                    'pack_due' => $newData['pack_due'] ?? 0,
                    'total' => $newData['total'],
                    'packs' => $newData['packs'],
                    'bill_no' => $newData['bill_no'],
                    'user_id' => 'c11',
                    'type' => 'updated',
                    'original_created_at' => \Carbon\Carbon::parse($sale->Date)
                        ->setTimeFrom(\Carbon\Carbon::parse($sale->created_at))
                        ->format('Y-m-d H:i:s'),
                    'original_updated_at' => $sale->updated_at,
                    'Date' => $formattedDate,
                ]);
            }

            DB::commit();

            // --- 9. SEND DETAILED UPDATE NOTIFICATION SMS ---
            if (! $request->boolean('group_follow_up')) try {
                $adminPhone = '94702758908';
                $now = now()->format('Y-m-d H:i');

                // Generate detailed Old vs New rows
                $oldRow = "OLD: {$originalData['item_code']}, Wt:{$originalData['weight']}, Pk:{$originalData['packs']}, Pr:{$originalData['price_per_kg']}, Kuliya:{$originalData['Kuliya']}, Tot:{$originalData['total']}";
                $newRow = "NEW: {$sale->item_code}, Wt:{$sale->weight}, Pk:{$sale->packs}, Pr:{$sale->price_per_kg}, Kuliya:{$sale->Kuliya}, Tot:{$sale->total}";

                $messageBody = "⚠️ SALE UPDATED\n" .
                    "Time: {$now}\n" .
                    "Cust: {$sale->customer_code}\n" .
                    "{$oldRow}\n" .
                    "{$newRow}\n" .
                    "Bill: " . ($sale->bill_no ?? 'N/A');

                // Using your existing library
                $textLKSMS = new \TextLK\SMS\TextLKSMSMessage();
                $textLKSMS->recipient($adminPhone)
                    ->message($messageBody)
                    ->senderId(env('TEXTLK_SENDER_ID', 'TextLKDemo'))
                    ->apiKey(env('TEXTLK_API_KEY'))
                    ->send();

                Log::info("Detailed update SMS sent for Sale ID: " . $sale->id);

            } catch (\Exception $smsEx) {
                Log::error("Update SMS Failed: " . $smsEx->getMessage());
            }

            return response()->json(['success' => true, 'sales' => $affectedSales->toArray()]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to update sales record: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }
    /**
     * Edit a record of an earlier day (sales_histories), from the Sales Entry date filter.
     * Same calculations as update(): commission from the rules, bag price from the item,
     * kuliya typed or per bag. Bill number and printed status stay as they are.
     * PUT /sales/history/{id}
     */
    public function updateHistory(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'customer_code' => 'required|string|max:255',
            'customer_name' => 'nullable|string|max:255',
            'supplier_code' => 'nullable|string|max:255',
            'item_code'     => 'required|string|max:255',
            'item_name'     => 'required|string|max:255',
            'weight'        => 'required|numeric|min:0',
            'price_per_kg'  => 'required|numeric|min:0',
            'packs'         => 'required|integer|min:0',
            'kuliya'        => 'nullable|numeric',
        ]);

        $row = DB::table('sales_histories')->where('id', $id)->first();
        if (!$row) {
            return response()->json(['success' => false, 'message' => 'Record not found in sales history.'], 404);
        }
        $currentUser = auth()->user();
        if ($currentUser && $currentUser->role === 'User' && property_exists($row, 'UniqueCode') && $row->UniqueCode !== null
            && (string) $row->UniqueCode !== (string) $currentUser->user_id) {
            return response()->json(['success' => false, 'message' => 'You can only edit your own records.'], 403);
        }

        try {
            $item = Item::where('no', $data['item_code'])->first();
            if (!$item) {
                return response()->json(['success' => false, 'message' => 'Item not found.'], 422);
            }
            $supplierCode = strtoupper(trim((string) ($data['supplier_code'] ?? $row->supplier_code)));
            $price = (float) $data['price_per_kg'];
            $weight = (float) $data['weight'];
            $packs = (int) $data['packs'];
            $bagPrice = (float) ($item->pack_cost ?? 0);
            $commission = $this->findCommissionAmount($data['item_code'], $supplierCode, $price);
            $supplierPrice = abs($price - $commission);
            $supplierTotal = $weight * $supplierPrice;
            $total = $weight * $price + $packs * $bagPrice;
            $kuliya = $request->filled('kuliya') ? (float) $data['kuliya'] : $this->calculateKuliya($packs);

            $fields = [
                'customer_code'      => strtoupper(trim($data['customer_code'])),
                'customer_name'      => $data['customer_name'] ?? $row->customer_name ?? null,
                'code'               => $data['item_code'],
                'supplier_code'      => $supplierCode,
                'item_code'          => $data['item_code'],
                'item_name'          => $data['item_name'],
                'weight'             => $weight,
                'SupplierWeight'     => $weight,
                'packs'              => $packs,
                'price_per_kg'       => $price,
                'commission_amount'  => $commission,
                'SupplierPricePerKg' => $supplierPrice,
                'SupplierTotal'      => $supplierTotal,
                'pack_due'           => $bagPrice,
                'CustomerPackLabour' => $bagPrice,
                'CustomerPackCost'   => $bagPrice,
                'total'              => $total,
                'profit'             => $total - $supplierTotal,
                'Kuliya'             => $kuliya,
                'updated'            => 'Y',
                'BillChangedOn'      => now(),
                'updated_at'         => now(),
            ];
            $columns = array_map('strtolower', Schema::getColumnListing('sales_histories'));
            $fields = array_filter($fields, fn ($k) => in_array(strtolower($k), $columns, true), ARRAY_FILTER_USE_KEY);

            DB::transaction(function () use ($row, $fields, $id) {
                // Adjustments report: the record before and after the change
                $this->logHistoryAdjustment((array) $row, 'original');
                DB::table('sales_histories')->where('id', $id)->update($fields);
                $this->logHistoryAdjustment((array) DB::table('sales_histories')->where('id', $id)->first(), 'updated');
            });

            $fresh = DB::table('sales_histories')->where('id', $id)->first();
            return response()->json(['success' => true, 'sales' => [$fresh]]);
        } catch (\Throwable $e) {
            Log::error('SalesEntryController@updateHistory FAILED', ['id' => $id, 'message' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * New record for an earlier day (Sales Entry date filter): saved in sales_histories with that
     * date, not in today's sales. Same calculations as store(). POST /sales/history
     */
    public function storeHistory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date'               => 'required|date_format:Y-m-d',
            'supplier_code'      => 'required|string|max:255',
            'customer_code'      => 'required|string|max:255',
            'customer_name'      => 'nullable|string|max:255',
            'item_code'          => 'required|string|exists:items,no',
            'item_name'          => 'required|string|max:255',
            'weight'             => 'required|numeric',
            'price_per_kg'       => 'required|numeric',
            'pack_due'           => 'nullable|numeric',
            'packs'              => 'required|numeric',
            'bill_no'            => 'nullable|string|max:255',
            'bill_printed'       => 'nullable|string|in:N,Y',
            'kuliya'             => 'nullable|numeric',
            'credit_transaction' => 'nullable|string|in:Y,N',
        ]);
        $workingDate = substr((string) (Setting::value('value') ?? now()->toDateString()), 0, 10);
        if ($validated['date'] >= $workingDate) {
            return response()->json(['message' => 'Records for ' . $validated['date'] . ' go to today\'s bills: clear the date to enter them.'], 422);
        }

        try {
            $item = Item::where('no', $validated['item_code'])->first();
            $bagWeightPerUnit = (float) ($item->bag_real_price ?? 0);
            $numPacks = (int) $validated['packs'];
            $pricePerKg = (float) $validated['price_per_kg'];
            $netWeight = (float) $validated['weight'] - $bagWeightPerUnit * $numPacks;
            $total = $netWeight * $pricePerKg;
            $kuliya = $request->filled('kuliya') ? (float) $validated['kuliya'] : $this->calculateKuliya($numPacks);
            $commission = $this->findCommissionAmount($validated['item_code'], $validated['supplier_code'], $pricePerKg);
            $supplierPrice = abs($pricePerKg - $commission);
            $supplierTotal = $netWeight * $supplierPrice;
            $bagPrice = $item->pack_cost ?? 0;
            $bagLabour = $item->pack_due ?? 0;
            $printed = $validated['bill_printed'] ?? null;

            $fields = [
                'supplier_code'         => $validated['supplier_code'],
                'customer_code'         => strtoupper($validated['customer_code']),
                'customer_name'         => $validated['customer_name'] ?? null,
                'code'                  => $validated['item_code'],
                'item_code'             => $validated['item_code'],
                'item_name'             => $validated['item_name'],
                'weight'                => $netWeight,
                'price_per_kg'          => $pricePerKg,
                'pack_due'              => $validated['pack_due'] ?? 0,
                'total'                 => $total,
                'packs'                 => $numPacks,
                'CustomerPackCost'      => $bagPrice,
                'CustomerPackLabour'    => $bagLabour,
                'SupplierWeight'        => $netWeight,
                'SupplierPricePerKg'    => $supplierPrice,
                'SupplierTotal'         => $supplierTotal,
                'SupplierPackCost'      => $bagPrice,
                'SupplierPackLabour'    => $bagLabour,
                'profit'                => $total - $supplierTotal,
                'breakdown_history'     => json_encode([['time' => now('Asia/Colombo')->format('h:i A'), 'weight' => (float) $validated['weight'], 'packs' => $numPacks]]),
                // Added to a bill that is already printed: printed with it; otherwise a new bill
                'Processed'             => $printed === 'Y' ? 'Y' : 'N',
                'CustomerBillEnteredOn' => now(),
                'UniqueCode'            => auth()->user()->user_id ?? null,
                'Date'                  => $validated['date'],
                'ip_address'            => $request->ip(),
                'bill_printed'          => $printed,
                'bill_no'               => $validated['bill_no'] ?? null,
                'commission_amount'     => $commission,
                'bag_real_weight'       => $bagWeightPerUnit,
                'Kuliya'                => $kuliya,
                'credit_transaction'    => $validated['credit_transaction'] ?? null,
                'created_at'            => now(),
                'updated_at'            => now(),
            ];
            $columns = array_map('strtolower', Schema::getColumnListing('sales_histories'));
            $fields = array_filter($fields, fn ($k) => in_array(strtolower($k), $columns, true), ARRAY_FILTER_USE_KEY);

            $id = DB::table('sales_histories')->insertGetId($fields);
            return response()->json(['success' => true, 'sales' => [DB::table('sales_histories')->where('id', $id)->first()]]);
        } catch (\Throwable $e) {
            Log::error('SalesEntryController@storeHistory FAILED', ['message' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /** F5 (hold) on an earlier day: these new records become that day's unprinted bill. POST /sales/history/hold */
    public function holdHistory(Request $request): JsonResponse
    {
        $data = $request->validate(['sales_ids' => 'required|array|min:1', 'sales_ids.*' => 'integer']);
        $rows = $this->ownHistoryRows($data['sales_ids']);
        $set = ['bill_printed' => 'N'];
        if (Schema::hasColumn('sales_histories', 'Processed')) $set['Processed'] = 'Y';
        DB::table('sales_histories')->whereIn('id', $rows->pluck('id'))
            ->where(fn ($q) => $q->whereNull('bill_printed')->orWhere('bill_printed', ''))->update($set);
        return response()->json(['success' => true]);
    }

    /**
     * Print a bill of an earlier day: its records get a bill number (the bill's own number when it
     * already has one) and are marked printed. No SMS. POST /sales/history/mark-printed
     */
    public function markHistoryPrinted(Request $request): JsonResponse
    {
        $data = $request->validate([
            'sales_ids'          => 'required|array|min:1',
            'sales_ids.*'        => 'integer',
            'credit_transaction' => 'nullable|string|in:Y,N',
        ]);
        try {
            $billNo = DB::transaction(function () use ($data) {
                $rows = $this->ownHistoryRows($data['sales_ids'], true);
                if ($rows->isEmpty()) {
                    throw new \RuntimeException('These records were not found in sales history.');
                }
                $billNo = $rows->first(fn ($r) => $r->bill_no !== null && $r->bill_no !== '')->bill_no ?? $this->generateNewBillNumber();
                $columns = array_map('strtolower', Schema::getColumnListing('sales_histories'));
                foreach ($rows as $r) {
                    $set = [
                        'bill_printed'           => 'Y',
                        'Processed'              => 'Y',
                        'bill_no'                => $billNo,
                        'FirstTimeBillPrintedOn' => $r->FirstTimeBillPrintedOn ?? now(),
                        'updated_at'             => now(),
                    ];
                    if (($r->bill_printed ?? null) === 'Y') $set['BillReprintAfterchanges'] = now();
                    if (!empty($data['credit_transaction'])) $set['credit_transaction'] = $data['credit_transaction'];
                    $set = array_filter($set, fn ($k) => in_array(strtolower($k), $columns, true), ARRAY_FILTER_USE_KEY);
                    DB::table('sales_histories')->where('id', $r->id)->update($set);
                }
                return $billNo;
            });
            return response()->json(['status' => 'success', 'bill_no' => $billNo]);
        } catch (\Throwable $e) {
            Log::error('SalesEntryController@markHistoryPrinted FAILED', ['message' => $e->getMessage()]);
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Delete a record of an earlier day. Same as deleting today's record: a printed one is logged
     * in the adjustments report (original + deleted) and the admin gets the SMS. DELETE /sales/history/{id}
     */
    public function destroyHistory(int $id): JsonResponse
    {
        $row = $this->ownHistoryRows([$id])->first();
        if (!$row) {
            return response()->json(['message' => 'Record not found in sales history.'], 404);
        }
        try {
            if (($row->bill_printed ?? null) === 'Y') {
                $this->logHistoryAdjustment((array) $row, 'original');
                $this->logHistoryAdjustment((array) $row, 'deleted');
                $this->notifyPrintedSaleDeleted($row);
            }
            DB::table('sales_histories')->where('id', $id)->delete();
            return response()->json(['success' => true]);
        } catch (\Throwable $e) {
            Log::error('SalesEntryController@destroyHistory FAILED', ['id' => $id, 'message' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /** SMS to the admin when a printed sale is deleted (today's or an earlier day's). Never blocks the delete. */
    private function notifyPrintedSaleDeleted(object $sale): void
    {
        try {
            $adminPhone = '94702758908';
            $now = now()->format('Y-m-d H:i');
            $date = isset($sale->Date) ? substr((string) $sale->Date, 0, 10) : null;

            $messageBody = "❌ PRINTED SALE DELETED\n" .
                "Time: {$now}\n" .
                ($date ? "Bill date: {$date}\n" : '') .
                "Bill: " . ($sale->bill_no ?? 'N/A') . "\n" .
                "Cust: {$sale->customer_code}\n" .
                "Item: {$sale->item_code}\n" .
                "Wt: {$sale->weight}, Pk: {$sale->packs}\n" .
                "Price: {$sale->price_per_kg}, Tot: {$sale->total}";

            $textLKSMS = new \TextLK\SMS\TextLKSMSMessage();
            $textLKSMS->recipient($adminPhone)
                ->message($messageBody)
                ->senderId(env('TEXTLK_SENDER_ID', 'TextLKDemo'))
                ->apiKey(env('TEXTLK_API_KEY'))
                ->send();

            Log::info("Deletion SMS sent for Printed Sale ID: " . $sale->id);
        } catch (\Throwable $smsEx) {
            // SMS errors are caught separately so the deletion still happens
            Log::error("Deletion SMS Failed: " . $smsEx->getMessage());
        }
    }

    /** sales_histories rows with these ids that the user may change (a User only their own). */
    private function ownHistoryRows(array $ids, bool $lock = false)
    {
        $query = DB::table('sales_histories')->whereIn('id', $ids);
        if ($lock) $query->lockForUpdate();
        $user = auth()->user();
        if ($user && $user->role === 'User' && Schema::hasColumn('sales_histories', 'UniqueCode')) {
            $query->where(fn ($q) => $q->whereNull('UniqueCode')->orWhere('UniqueCode', $user->user_id));
        }
        return $query->get();
    }

    /** One Salesadjustment row for a history edit (best effort: a logging problem never blocks the edit). */
    private function logHistoryAdjustment(array $r, string $type): void
    {
        try {
            Salesadjustment::create([
                'customer_code' => $r['customer_code'] ?? null,
                'supplier_code' => $r['supplier_code'] ?? null,
                'code'          => $r['item_code'] ?? null,
                'item_code'     => $r['item_code'] ?? null,
                'item_name'     => $r['item_name'] ?? null,
                'weight'        => $r['weight'] ?? 0,
                'price_per_kg'  => $r['price_per_kg'] ?? 0,
                'pack_due'      => $r['pack_due'] ?? 0,
                'total'         => $r['total'] ?? 0,
                'packs'         => $r['packs'] ?? 0,
                'bill_no'       => $r['bill_no'] ?? null,
                'user_id'       => 'c11',
                'type'          => $type,
                'original_created_at' => $r['created_at'] ?? null,
                'original_updated_at' => $r['updated_at'] ?? null,
                'Date'          => isset($r['Date']) ? substr((string) $r['Date'], 0, 10) : now()->format('Y-m-d'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('History edit adjustment log failed: ' . $e->getMessage());
        }
    }

    /**
     * Commission per kg for a sale, from the commission rules (see Commission::amountFor).
     */
    private function findCommissionAmount($itemCode, $supplierCode, $pricePerKg): float
    {
        return Commission::amountFor($itemCode, $supplierCode, $pricePerKg);
    }

/** Kuliya charged for each bag (pack). */
private const KULIYA_PER_BAG = 40;

/**
 * Kuliya = number of bags x 40, for every item.
 * Used only when no kuliya is sent: a value typed in Sales Entry always wins.
 */
private function calculateKuliya($packs): float
{
    return round(max(0, (float) $packs) * self::KULIYA_PER_BAG, 2);
}
    public function calculateKuliyaApi(Request $request)
    {
        $request->validate([
            'item_code' => 'required|string',
            'item_name' => 'required|string',
            'weight' => 'required|numeric',
            'packs' => 'required|numeric',
            'bag_real_weight' => 'nullable|numeric',
        ]);

        $kuliya = $this->calculateKuliya($request->packs);

        return response()->json(['kuliya' => $kuliya]);
    }
    public function destroy(Sale $sale)
    {
        try {
            // 1. Get setting date safely
            $settingDate = Setting::value('value') ?? now();
            $formattedDate = Carbon::parse($settingDate)->format('Y-m-d');

            // Check if the bill was printed to handle adjustments and SMS
            if ($sale->bill_printed === 'Y') {

                // --- A. Log to Salesadjustment Table ---
                $adjustmentData = [
                    'customer_code' => $sale->customer_code,
                    'supplier_code' => $sale->supplier_code,
                    'code' => $sale->item_code,
                    'item_code' => $sale->item_code,
                    'item_name' => $sale->item_name,
                    'weight' => $sale->weight,
                    'price_per_kg' => $sale->price_per_kg,
                    'total' => $sale->total,
                    'packs' => $sale->packs,
                    'bill_no' => $sale->bill_no,
                    'original_created_at' => $sale->created_at,
                    'Date' => $formattedDate,
                ];

                Salesadjustment::create($adjustmentData + ['type' => 'original']);
                Salesadjustment::create($adjustmentData + ['type' => 'deleted']);

                // --- B. Send Deleted Notification SMS ---
                $this->notifyPrintedSaleDeleted($sale);
            }

            // 2. Perform actual deletion and update stock
            $saleCode = $sale->code;
            $sale->delete();
            $this->updateGrnRemainingStock($saleCode);

            return response()->json([
                'success' => true,
                'message' => 'Sales record deleted successfully.'
            ]);

        } catch (\Exception $e) {
            Log::error('Error deleting sale', [
                'sale_id' => $sale->id ?? null,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while deleting the sale.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }


    public function updateGrnRemainingStock(): void
    {
        // Fetch all GRN entries and group them by their unique 'code'
        $grnEntriesByCode = GrnEntry::all()->groupBy('code');

        // Fetch all sales and sales history entries
        $currentSales = Sale::all()->groupBy('code');
        $historicalSales = SalesHistory::all()->groupBy('code');

        foreach ($grnEntriesByCode as $grnCode => $entries) {
            // Calculate the total original packs and weight for the current GRN code
            $totalOriginalPacks = $entries->sum('original_packs');
            $totalOriginalWeight = $entries->sum('original_weight');
            $totalWastedPacks = $entries->sum('wasted_packs');
            $totalWastedWeight = $entries->sum('wasted_weight');

            // Sum up packs and weight from sales for this specific GRN code
            $totalSoldPacks = 0;
            if (isset($currentSales[$grnCode])) {
                $totalSoldPacks += $currentSales[$grnCode]->sum('packs');
            }
            if (isset($historicalSales[$grnCode])) {
                $totalSoldPacks += $historicalSales[$grnCode]->sum('packs');
            }

            $totalSoldWeight = 0;
            if (isset($currentSales[$grnCode])) {
                $totalSoldWeight += $currentSales[$grnCode]->sum('weight');
            }
            if (isset($historicalSales[$grnCode])) {
                $totalSoldWeight += $historicalSales[$grnCode]->sum('weight');
            }

            // Calculate remaining stock based on all original, sold, and wasted amounts
            $remainingPacks = $totalOriginalPacks - $totalSoldPacks - $totalWastedPacks;
            $remainingWeight = $totalOriginalWeight - $totalSoldWeight - $totalWastedWeight;

            // Update each individual GRN entry with the new remaining values
            foreach ($entries as $grnEntry) {
                $grnEntry->packs = max($remainingPacks, 0);
                $grnEntry->weight = max($remainingWeight, 0);
                $grnEntry->save();
            }
        }
    }


    public function saveAsUnprinted(Request $request)
    {

        $validated = $request->validate([
            'sale_ids' => 'required|array',
            'sale_ids.*' => 'integer|exists:sales,id', // Check that each ID exists
        ]);

        if (!empty($validated['sale_ids'])) {
            Sale::whereIn('id', $validated['sale_ids'])->update(['is_printed' => 0]);
        }

        return response()->json(['success' => true]);
    }

    public function getUnprintedSales($customer_code)
    {
        $sales = Sale::where('customer_code', $customer_code)
            ->where('bill_printed', 'N')
            ->get();

        // Return the sales records as a JSON response
        return response()->json($sales);
    }
    public function getAllSalesData()
    {
        try {
            // Fetch all sales records from the database
            $allSales = Sale::all();

            // Return the sales records as a JSON response
            return response()->json($allSales);

        } catch (\Exception $e) {
            // Log the full error for server-side debugging
            Log::error('Failed to retrieve sales data: ' . $e->getMessage(), [
                'exception_file' => $e->getFile(),
                'exception_line' => $e->getLine(),
                'exception_trace' => $e->getTraceAsString(),
            ]);

            // Return a detailed error response to the client
            return response()->json([
                'error' => 'Failed to retrieve sales data.',
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ], 500);
        }
    }
    public function getAllSales()
    {
        $sales = Sale::all(); // or your logic
        return response()->json(['sales' => $sales]);
    }

    public function getLoanAmount(Request $request)
    {
        // Validate the request to ensure a customer_short_name is present.
        $request->validate(['customer_short_name' => 'required|string']);

        $customerShortName = $request->input('customer_short_name');

        // Sum of 'old' loan_type amounts
        $oldSum = CustomersLoan::where('customer_short_name', $customerShortName)
            ->where('loan_type', 'old')
            ->sum('amount');

        // Sum of 'today' loan_type amounts
        $todaySum = CustomersLoan::where('customer_short_name', $customerShortName)
            ->where('loan_type', 'today')
            ->sum('amount');

        // Calculate total loan amount based on your logic
        if ($todaySum == 0) {
            $totalLoanAmount = $oldSum;
        } else {
            $totalLoanAmount = $todaySum - $oldSum;
        }

        // Return the sum as a JSON response.
        return response()->json(['total_loan_amount' => $totalLoanAmount]);
    }


    public function updateGivenAmount(Request $request, Sale $sale)
    {
        $validated = $request->validate([
            'given_amount' => 'required|numeric|min:0',
            // Validate that credit_transaction is either Y or N
            'credit_transaction' => 'sometimes|string|in:Y,N',
        ]);

        // 🔹 Update the sale with both the amount and the credit flag
        $sale->update([
            'given_amount' => $validated['given_amount'],
            // Fallback to 'N' if the frontend doesn't send it for some reason
            'credit_transaction' => $request->get('credit_transaction', 'N'),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Given amount and credit status updated successfully',
            'sale' => $sale->fresh() // .fresh() ensures you return the latest DB state
        ]);
    }
    private function reportMessage(?string $error): string
    {
        return $error === null ? ' Daily report emailed.' : " Daily report NOT emailed: {$error}";
    }

    /** POST /sales/day-report-email { date }: sends the daily report of a day again. Moves nothing. */
    public function emailDayReport(Request $request, DailyReport $reports)
    {
        $date = $request->validate(['date' => 'required|date_format:Y-m-d'])['date'];
        $report = $reports->build($date);
        if ($reports->isEmpty($report)) {
            return response()->json(['message' => "Nothing is recorded for {$date}."], 404);
        }
        if ($error = $reports->send($report)) {
            return response()->json(['message' => "Report not sent: {$error}"], 500);
        }
        return response()->json(['message' => "Daily report of {$date} emailed."]);
    }

    public function processDay(Request $request)
    {
        // ✅ Use selected date from frontend
        $processLogDate = $request->input('date') ?? now()->toDateString();

        // ✅ Get last stored date from settings.value (ONLY for adjustments)
        $lastSetting = \App\Models\Setting::where('key', 'last_day_started_date')->first();
        $adjustmentDate = $lastSetting ? $lastSetting->value : $processLogDate;

        // The owner's daily report is read before anything is moved or cleared. A problem with it
        // never stops the day end.
        $reports = app(DailyReport::class);
        $report = $reportError = null;
        try {
            $report = $reports->build($reports->salesDay(), true, $processLogDate);
        } catch (\Throwable $e) {
            Log::error('Day end: daily report not made: ' . $e->getMessage(), ['line' => $e->getFile() . ':' . $e->getLine()]);
            $reportError = 'the report could not be made';
        }

        // 1️⃣ Fetch Current Sales
        $allSales = Sale::all();
        $totalRecordsToMove = $allSales->count();

        if ($totalRecordsToMove === 0) {
            // New Supplier Bills are moved to history even on a day with no sales
            $nsbError = null;
            try {
                $this->ensureNewSupplierBillHistoryTables();
                $nsbMoved = $this->moveNewSupplierBillsToHistory();
            } catch (\Throwable $e) {
                Log::error('Day end: moving new supplier bills failed: ' . $e->getMessage());
                $nsbMoved = 0;
                $nsbError = $e->getMessage();
            }
            if ($nsbMoved > 0 && $nsbError === null) {
                \App\Models\Setting::updateOrCreate(['key' => 'last_day_started_date'], ['value' => $processLogDate]);
                $reportError = $report ? $reports->send($report) : $reportError;
                return response()->json([
                    'success' => true,
                    'message' => "No sales today. {$nsbMoved} new supplier bill(s) moved to history." . $this->reportMessage($reportError),
                    'email_sent' => $reportError === null,
                    'new_supplier_bills_moved' => $nsbMoved,
                ]);
            }
            return response()->json([
                'success' => false,
                'message' => "Sales table is empty." . ($nsbError ? " New supplier bills not moved: {$nsbError}" : ''),
                'new_supplier_bills_moved' => $nsbMoved,
            ], 404);
        }

        // advance_created_date is a text column that can hold non-date values,
        // so match the date prefix instead of DATE() which errors in strict mode
        // Advances dated on or before the processed day are cleared. The column may hold a
        // plain date or a JSON string ("2026-11-16" with quotes), so quotes are removed first.
        Supplier::whereNotNull('advance_created_date')
            ->whereRaw("substr(replace(advance_created_date, '\"', ''), 1, 10) <= ?", [$processLogDate])
            ->update([
                'advance_amount' => 0,
                'advance_created_date' => null
            ]);

        // History tables for New Supplier Bills: created here if the deploy's migrate did not
        // (table creation must happen before the transaction starts)
        $nsbError = null;
        try {
            $this->ensureNewSupplierBillHistoryTables();
        } catch (\Throwable $e) {
            Log::error('Day end: could not create new supplier bill history tables: ' . $e->getMessage());
            $nsbError = $e->getMessage();
        }

        \DB::beginTransaction();

        try {

            // Move Sales → SalesHistory. Only columns that also exist in sales_histories are
            // copied, so a column missing there (e.g. a migration not run yet) cannot stop the day end.
            $historyData = [];
            $historyColumns = array_flip(Schema::getColumnListing('sales_histories'));
            $allowedColumns = array_values(array_filter(
                (new \App\Models\Sale())->getFillable(),
                fn ($col) => isset($historyColumns[$col]) && $col !== 'id'
            ));

            foreach ($allSales as $sale) {
                $data = $sale->only($allowedColumns);
                if (isset($historyColumns['bag_real_weight'])) {
                    $data['bag_real_weight'] = $sale->bag_real_weight ?? 0;
                }

                foreach ($data as $key => $value) {
                    if (is_array($value)) {
                        $data[$key] = json_encode($value);
                    }
                }

                $historyData[] = $data;
            }

            // Insert in chunks: one huge insert can pass MySQL's placeholder limit on a busy day
            foreach (array_chunk($historyData, 300) as $chunk) {
                \App\Models\SalesHistory::insert($chunk);
            }
            \App\Models\Sale::query()->delete();

            // Move printed New Supplier Bills → history_new_supplier_bills. A problem here is
            // logged and does not stop the day end (those bills just stay for the next day end).
            try {
                $nsbMoved = $this->moveNewSupplierBillsToHistory();
            } catch (\Throwable $e) {
                Log::error('Day end: moving new supplier bills failed: ' . $e->getMessage());
                $nsbMoved = 0;
                $nsbError = $e->getMessage();
            }

            // ✅ SAVE SELECTED DATE TO SETTINGS
            \App\Models\Setting::updateOrCreate(
                ['key' => 'last_day_started_date'],
                ['value' => $processLogDate]
            );

            \DB::commit();

            // The day end is saved at this point: an email problem is reported, not an error
            $reportError = $report ? $reports->send($report) : $reportError;

            return response()->json([
                'success' => true,
                'message' => "Process complete. {$nsbMoved} new supplier bill(s) moved to history."
                    . ($nsbError ? " New supplier bills NOT moved: {$nsbError}" : '') . $this->reportMessage($reportError),
                'email_sent' => $reportError === null,
                'new_supplier_bills_moved' => $nsbMoved,
                'adjustment_date_used' => $adjustmentDate,
                'saved_date' => $processLogDate
            ]);

        } catch (\Throwable $e) {
            \DB::rollBack();
            Log::error('Day end failed: ' . $e->getMessage(), ['line' => $e->getFile() . ':' . $e->getLine()]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }
    /**
     * Day end: moves ALL bills of the New Supplier Bills dashboard (printed and held, with their
     * item lines) from new_supplier_bills / new_supplier_bill_items into history_new_supplier_bills /
     * history_new_supplier_bill_items, then deletes them from the live tables. Only columns that exist in both tables are
     * copied. Returns the number of bills moved (0 when the history tables do not exist yet).
     */
    /** Creates the New Supplier Bills history tables if they do not exist (same as the migration). */
    private function ensureNewSupplierBillHistoryTables(): void
    {
        if (Schema::hasTable('history_new_supplier_bills') && Schema::hasTable('history_new_supplier_bill_items')) {
            return;
        }
        $migration = require database_path('migrations/2026_11_18_000100_create_history_new_supplier_bills_tables.php');
        $migration->up();
        // Supplier / customer bill type, so the day end keeps it
        $billType = require database_path('migrations/2026_11_28_000000_add_bill_type_to_new_supplier_bills.php');
        $billType->up();
    }

    private function moveNewSupplierBillsToHistory(): int
    {
        $bills = 'new_supplier_bills';
        $items = 'new_supplier_bill_items';
        $hBills = 'history_new_supplier_bills';
        $hItems = 'history_new_supplier_bill_items';

        if (!Schema::hasTable($bills) || !Schema::hasTable($hBills) || !Schema::hasTable($hItems)) {
            throw new \RuntimeException('history_new_supplier_bills / history_new_supplier_bill_items table is missing');
        }

        $billCols = array_values(array_intersect(Schema::getColumnListing($bills), Schema::getColumnListing($hBills)));
        $billCols = array_values(array_diff($billCols, ['id']));
        $hasItems = Schema::hasTable($items);
        $itemCols = $hasItems
            ? array_values(array_diff(array_intersect(Schema::getColumnListing($items), Schema::getColumnListing($hItems)), ['id']))
            : [];

        // Every bill moves: printed and held
        $ids = DB::table($bills)->pluck('id');
        if ($ids->isEmpty()) {
            return 0;
        }

        $moved = 0;
        DB::transaction(function () use ($ids, $bills, $items, $hBills, $hItems, $billCols, $itemCols, $hasItems, &$moved) {
            $now = now();
            foreach ($ids->chunk(200) as $chunk) {
                $rows = DB::table($bills)->whereIn('id', $chunk)->get();
                $lines = $hasItems
                    ? DB::table($items)->whereIn('new_supplier_bill_id', $chunk)->orderBy('id')->get()->groupBy('new_supplier_bill_id')
                    : collect();

                foreach ($rows as $row) {
                    // A bill already in history (e.g. an earlier day end stopped half way) is not copied twice
                    $historyId = DB::table($hBills)->where('original_id', $row->id)->value('id');
                    if (!$historyId) {
                        $data = ['original_id' => $row->id, 'moved_at' => $now];
                        foreach ($billCols as $col) {
                            $data[$col] = $row->{$col};
                        }
                        $historyId = DB::table($hBills)->insertGetId($data);

                        $itemRows = [];
                        foreach ($lines->get($row->id, collect()) as $line) {
                            $item = ['original_id' => $line->id, 'history_new_supplier_bill_id' => $historyId];
                            foreach ($itemCols as $col) {
                                $item[$col] = $line->{$col};
                            }
                            $itemRows[] = $item;
                        }
                        if ($itemRows) {
                            DB::table($hItems)->insert($itemRows);
                        }
                    }
                    $moved++;
                }

                if ($hasItems) {
                    DB::table($items)->whereIn('new_supplier_bill_id', $chunk)->delete();
                }
                DB::table($bills)->whereIn('id', $chunk)->delete();
            }
        });

        return $moved;
    }

    public function viewPublicBill($token)
    {
        $bill = DB::table('bill_links')->where('token', $token)->first();

        if (!$bill) {
            return response()->json(['message' => 'Bill not found'], 404);
        }

        return response()->json($bill);
    }
    public function bulkUpdateSupplier(Request $request)
    {
        try {
            $validated = $request->validate([
                'sale_ids' => 'required|array',
                'sale_ids.*' => 'exists:sales,id',
                'supplier_code' => 'required|string|max:255'
            ]);

            $updatedSales = [];
            foreach ($validated['sale_ids'] as $saleId) {
                $sale = Sale::find($saleId);
                $sale->supplier_code = strtoupper($validated['supplier_code']);
                $sale->save();
                $updatedSales[] = $sale;
            }

            return response()->json([
                'success' => true,
                'sales' => $updatedSales,
                'message' => count($updatedSales) . ' records updated successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }
    public function bulkUpdateCustomer(Request $request)
    {
        try {
            $validated = $request->validate([
                'sale_ids' => 'required|array',
                'sale_ids.*' => 'exists:sales,id',
                'customer_code' => 'required|string|max:255'
            ]);

            $updatedSales = [];
            foreach ($validated['sale_ids'] as $saleId) {
                $sale = Sale::find($saleId);
                $sale->customer_code = strtoupper($validated['customer_code']);
                $sale->save();
                $updatedSales[] = $sale;
            }

            return response()->json([
                'success' => true,
                'sales' => $updatedSales,
                'message' => count($updatedSales) . ' records updated successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }
    public function getTodaysKuliya(Request $request)
    {
        try {
            // Fetch all sales with Kuliya > 0 (no date filter)
            $kuliyaRecords = Sale::where('Kuliya', '>', 0)
                ->select(
                    'id',
                    'customer_name',
                    'customer_code',
                    'bill_no',
                    'Kuliya',
                    'created_at'
                )
                ->orderBy('created_at', 'desc')
                ->get();

            // Calculate total Kuliya
            $totalKuliya = $kuliyaRecords->sum('Kuliya');

            return response()->json([
                'success' => true,
                'data' => $kuliyaRecords,
                'total' => $totalKuliya,
                'record_count' => $kuliyaRecords->count()
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch Kuliya data',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function getAllSales2()
    {
        try {
            $currentUser = auth()->user();

            if (!$currentUser) {
                return response()->json(['error' => 'Unauthorized'], 401);
            }

            $query = Sale::query();

            // Filter by user role if needed
            if ($currentUser->role === 'User') {
                $query->where('UniqueCode', $currentUser->user_id);
            }

            $allSales = $query->orderBy('created_at', 'desc')->get();

            return response()->json([
                'success' => true,
                'sales' => $allSales,
                'count' => $allSales->count()
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to fetch all sales: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'error' => 'Failed to fetch sales data.',
                'message' => $e->getMessage()
            ], 500);
        }
    }


}