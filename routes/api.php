<?php

use App\Http\Controllers\FarmerLoanController;
use App\Http\Controllers\ReportController2;
use App\Http\Controllers\SupplierLoanController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\ItemController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\GrnEntryController;
use App\Http\Controllers\CustomersLoanController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\SalesEntryController;
use App\Http\Controllers\CommissionController;
use App\Http\Controllers\NewSupplierBillController;
use App\Http\Controllers\AccountsController;
use App\Http\Controllers\CustomerChequeController;
use App\Http\Controllers\KuliyaWorkerController;
use App\Http\Controllers\StockManagementController;
use App\Http\Controllers\ManualLoanController;
use App\Http\Controllers\SupplierFullReportController;
use App\Http\Controllers\TtsController;
use App\Models\Setting;

// ----------------------------------------------------------------------
// 🚨 PUBLIC ROUTES (No Authentication Required) 🚨
// ----------------------------------------------------------------------

// AUTH
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

// PUBLIC COMMISSION ITEM OPTIONS
Route::get('/items/options', [CommissionController::class, 'getItemOptions']);


// ----------------------------------------------------------------------
// ✅ PROTECTED ROUTES (Requires 'auth:sanctum') 
// ----------------------------------------------------------------------
Route::middleware('auth:sanctum')->group(function () {
    // SINHALA TEXT-TO-SPEECH (bill total announcement on F1 print)
    Route::post('/tts/speak', [TtsController::class, 'synthesize']);

    Route::put('/sales/bulk-update-supplier', [SupplierController::class, 'bulkUpdateSupplier']);
    // Supplier report: edit SupplierWeight / SupplierPricePerKg of sales records
    Route::put('/sales/supplier-values', [SupplierController::class, 'updateSupplierValues']);
    // CUSTOMERS
    Route::get('/suppliers/loan-summary', [SupplierLoanController::class, 'getLoanTakenSummary']);
    Route::get('/customers', [CustomerController::class, 'apiIndex']);
    Route::post('/customers', [CustomerController::class, 'apiStore']);
    Route::post('/customers/update/{customer}', [CustomerController::class, 'apiUpdate']);
    Route::delete('/customers/{customer}', [CustomerController::class, 'apiDestroy']);
    //new supplier dashboarrd routes
    Route::get('/suppliers/all-codes', [SupplierFullReportController::class, 'codes']);
    Route::get('/suppliers/full-report', [SupplierFullReportController::class, 'show']);
    //Kuliya Report
    Route::get('/sales/todays-kuliya', [SalesEntryController::class, 'getTodaysKuliya']);
    // Today's Bag Cost window: workers + salaries per day
    Route::get('/kuliya-workers', [KuliyaWorkerController::class, 'index']);
    Route::post('/kuliya-workers', [KuliyaWorkerController::class, 'store']);
    Route::put('/kuliya-workers/{id}', [KuliyaWorkerController::class, 'update']);
    Route::delete('/kuliya-workers/{id}', [KuliyaWorkerController::class, 'destroy']);
    // Stock Management (bottom bar): sold per supplier + item, goods bought typed by hand, balance note
    Route::get('/stock-management', [StockManagementController::class, 'index']);
    Route::put('/stock-management', [StockManagementController::class, 'save']);
    Route::get('/stock-balances', [StockManagementController::class, 'balances']);
    Route::post('/stock-balances/allocations', [StockManagementController::class, 'storeAllocation']);
    Route::put('/stock-balances/allocations/{id}', [StockManagementController::class, 'updateAllocation'])->whereNumber('id');
    Route::delete('/stock-balances/allocations/{id}', [StockManagementController::class, 'destroyAllocation'])->whereNumber('id');
    //fetching sales to table bellow
    Route::get('/sales/all-sales-data', [SalesEntryController::class, 'getAllSales2']);

    // ACCOUNTS (bottom bar): customers / suppliers from the sales table, workers data entry
    Route::get('/accounts/customers', [AccountsController::class, 'customers']);
    Route::get('/accounts/customers/{code}', [AccountsController::class, 'customerBills']);
    Route::get('/accounts/customer-balance/{code}', [AccountsController::class, 'customerBalance']);
    Route::post('/accounts/customers/{code}/settlements', [AccountsController::class, 'storeSettlement']);
    Route::delete('/accounts/customer-settlements/{id}', [AccountsController::class, 'destroySettlement']);
    // Loans typed in by hand (old customer loans / supplier loans) and their payments
    Route::get('/accounts/customer-loans', [ManualLoanController::class, 'customerLoans']);
    Route::post('/accounts/customer-loans', [ManualLoanController::class, 'storeCustomerLoan']);
    Route::post('/accounts/customer-loans/{id}/settlements', [ManualLoanController::class, 'settleCustomerLoan']);
    Route::put('/accounts/customer-loans/source', [ManualLoanController::class, 'setCustomerLoanSource']);
    Route::put('/accounts/customer-loans/{id}', [ManualLoanController::class, 'updateCustomerLoan']);
    Route::delete('/accounts/customer-loans/{id}', [ManualLoanController::class, 'destroyCustomerLoan']);
    Route::get('/accounts/supplier-loans', [ManualLoanController::class, 'supplierLoans']);
    Route::post('/accounts/supplier-loans', [ManualLoanController::class, 'storeSupplierLoan']);
    Route::post('/accounts/supplier-loans/{id}/settlements', [ManualLoanController::class, 'settleSupplierLoan']);
    Route::delete('/accounts/supplier-loans/{id}', [ManualLoanController::class, 'destroySupplierLoan']);
    Route::delete('/accounts/supplier-loan-settlements/{id}', [ManualLoanController::class, 'destroySupplierPayment']);
    Route::get('/accounts/suppliers', [AccountsController::class, 'suppliers']);
    Route::get('/accounts/suppliers/{code}', [AccountsController::class, 'supplierBills']);
    Route::post('/accounts/suppliers/{code}/settlements', [AccountsController::class, 'storeSupplierSettlement']);
    Route::delete('/accounts/supplier-settlements/{id}', [AccountsController::class, 'destroySupplierSettlement']);
    Route::put('/accounts/supplier-lines', [AccountsController::class, 'updateSupplierLines']);
    Route::get('/accounts/cheques', [CustomerChequeController::class, 'index']);
    Route::post('/accounts/cheques', [CustomerChequeController::class, 'store']);
    Route::put('/accounts/cheques/{id}', [CustomerChequeController::class, 'update']);
    Route::patch('/accounts/cheques/{id}/status', [CustomerChequeController::class, 'updateStatus']);
    Route::delete('/accounts/cheques/{id}', [CustomerChequeController::class, 'destroy']);
    Route::get('/accounts/workers', [AccountsController::class, 'workers']);
    Route::post('/accounts/workers', [AccountsController::class, 'storeWorker']);
    Route::put('/accounts/workers/{worker}', [AccountsController::class, 'updateWorker']);
    Route::delete('/accounts/workers/{worker}', [AccountsController::class, 'destroyWorker']);

    // NEW SUPPLIER BILLS dashboard (tables: new_supplier_bills, new_supplier_bill_items)
    Route::get('/new-supplier-bills/options', [NewSupplierBillController::class, 'options']);
    Route::get('/new-supplier-bills/commission', [NewSupplierBillController::class, 'commission']);
    Route::post('/new-supplier-bills/{newSupplierBill}/mark-printed', [NewSupplierBillController::class, 'markPrinted']);
    Route::apiResource('new-supplier-bills', NewSupplierBillController::class)
        ->parameters(['new-supplier-bills' => 'newSupplierBill']);

    // ITEMS
    Route::apiResource('items', ItemController::class);
    Route::get('items/search/{query}', [ItemController::class, 'search']);

    // ----------------------------------------------------------------------
    // 🆕 SUPPLIER ROUTES (Custom + Resource)
    // ----------------------------------------------------------------------

    // ✔ Custom supplier reports
    Route::get('/suppliers/bill-status-summary', [SupplierController::class, 'getSupplierBillStatusSummary']);
    Route::get('/suppliers/supplierloans', [SupplierLoanController::class, 'getSupplierBillStatusSummary2']);
    Route::get('/suppliers/{supplierCode}/details', [SupplierController::class, 'getSupplierDetails']);

    // ✔ Default REST API (index, store, update, delete)
    Route::apiResource('suppliers', SupplierController::class);
    Route::get('suppliers/search/{query}', [SupplierController::class, 'search']);


    // ----------------------------------------------------------------------
    // GRN ENTRY ROUTES
    // ----------------------------------------------------------------------
    Route::get('/grn-entries/latest', [GrnEntryController::class, 'getLatestEntries']);
    Route::get('/grn-entries/create-data', [GrnEntryController::class, 'createData']);
    Route::get('/grn-entries/code/{code}', [GrnEntryController::class, 'getByCode']);

    Route::apiResource('grn-entries', GrnEntryController::class);

    // CUSTOMER LOANS
    Route::get('/customers-loans', [CustomersLoanController::class, 'index']);
    Route::post('/customers-loans', [CustomersLoanController::class, 'store']);
    Route::get('/customers-loans/{customerId}/total', [CustomersLoanController::class, 'getCustomerLoanTotal']);
    Route::put('/customers-loans/{id}', [CustomersLoanController::class, 'update']);
    Route::delete('/customers-loans/{id}', [CustomersLoanController::class, 'destroy']);
    Route::post('/customers-loans/{id}/settle', [CustomersLoanController::class, 'settleLoan'])->whereNumber('id');

    // GRN UPDATE
    Route::get('/not-changing-grns', [GrnEntryController::class, 'getNotChangingGRNs']);
    Route::get('/grn/balance/{code}', [GrnEntryController::class, 'getGrnBalance']);
    Route::post('/grn/store2', [GrnEntryController::class, 'store2']);
    Route::delete('/grn/delete/update/{id}', [GrnEntryController::class, 'destroyupdate']);

    // REPORTS
    Route::get('/allitems', [ReportController::class, 'fetchItems']);
    Route::get('/item-report', [ReportController::class, 'itemReport']);
    Route::post('/report/weight', [ReportController::class, 'getweight']);
    Route::get('/grncodes', [ReportController::class, 'getGrnEntries']);
    Route::post('/report/sale-code', [ReportController::class, 'getGrnSalecodereport']);
    Route::post('/reports/salesadjustment/filter', [ReportController::class, 'salesAdjustmentReport']);
    Route::get('/reports/grn-sales-overview', [ReportController::class, 'getGrnSalesOverviewReport']);
    Route::get('/reports/grn-sales-overview2', [ReportController::class, 'getGrnSalesOverviewReport2']);
    Route::get('/suppliersall', [ReportController::class, 'getSuppliers']);
    Route::get('/customersall', [ReportController::class, 'getCustomers']);
    Route::get('/bill-numbers', [ReportController::class, 'getBillNumbers']);
    Route::get('/company-info', [ReportController::class, 'getCompanyInfo']);
    Route::get('/sales-report', [ReportController::class, 'salesReport']);
    Route::get('/sales-report/filter-options', [ReportController::class, 'salesReportFilterOptions']);

    Route::prefix('reports')->group(function () {
        Route::post('/generate', [ReportController::class, 'generateReport']);
        Route::post('/download-pdf', [ReportController::class, 'downloadPDF']);
        Route::post('/download-excel', [ReportController::class, 'downloadExcel']);
    });

    // LOAN REPORT
    Route::get('/customers-loans/report', [ReportController::class, 'loanReport']);

    // GRN REPORT
    Route::get('/grn-codes', [ReportController::class, 'fetchGrnCodes']);
    Route::get('/grn-report', [ReportController::class, 'grnReport2']);
    Route::get('/financial-report', [ReportController2::class, 'getFinancialData']);
    // routes/api.php
    Route::get('/settings', function () {
        // We fetch the first record. 
        // If you have multiple keys, use: Setting::where('key', 'your_key')->first();
        $setting = Setting::first();

        if (!$setting) {
            return response()->json(['value' => 'No Data'], 404);
        }

        // Return the whole object or just the value column
        return response()->json([
            'value' => $setting->value,
            'company' => $setting->CompanyName, // Optional: if you need it later
        ]);
    });


    // SALES
    Route::get('/sales', [SalesEntryController::class, 'index']);
    Route::get('/sales/history', [SalesEntryController::class, 'historyByDate']);
    Route::get('/sales/unprinted-dates', [SalesEntryController::class, 'unprintedDates']);
    Route::put('/sales/history/{id}', [SalesEntryController::class, 'updateHistory'])->whereNumber('id');
    Route::post('/sales/history', [SalesEntryController::class, 'storeHistory']);
    Route::post('/sales/history/hold', [SalesEntryController::class, 'holdHistory']);
    Route::post('/sales/history/mark-printed', [SalesEntryController::class, 'markHistoryPrinted']);
    Route::delete('/sales/history/{id}', [SalesEntryController::class, 'destroyHistory'])->whereNumber('id');
    Route::post('/sales', [SalesEntryController::class, 'store']);
    Route::put('/sales/{sale}', [SalesEntryController::class, 'update']);
    Route::delete('/sales/{sale}', [SalesEntryController::class, 'destroy']);
    Route::post('/sales/mark-printed', [SalesEntryController::class, 'markAsPrinted']);
    Route::post('/sales/confirm-print', [SalesEntryController::class, 'confirmPrint']);
    Route::post('/sales/cancel-print', [SalesEntryController::class, 'cancelPrint']);
    Route::post('/sales/mark-all-processed', [SalesEntryController::class, 'markAllAsProcessed']);
    Route::put('/sales/{sale}/given-amount', [SalesEntryController::class, 'updateGivenAmount']);

    // CUSTOMER LOAN FETCH
    Route::post('/get-loan-amount', [SalesEntryController::class, 'getLoanAmount']);

    // COMMISSIONS (CRUD)
    Route::resource('commissions', CommissionController::class)->except(['create', 'edit']);

    //suplier bill number
    Route::get('/generate-f-series-bill', [SupplierController::class, 'generateFSeriesBill']);
    //supplier report
    Route::get('sales/profit-by-supplier', [SupplierController::class, 'getProfitBySupplier']);
    //supplier bill no
    Route::post('/suppliers/mark-as-printed', [SupplierController::class, 'marksuppliers']);
    Route::post('/suppliers/confirm-print', [SupplierController::class, 'confirmPrint']);
    Route::post('/suppliers/cancel-print', [SupplierController::class, 'cancelPrint']);
    Route::get('/suppliers/bill/{billNo}/details', [SupplierController::class, 'getBillDetails']);
    Route::get('/suppliers/{supplierCode}/unprinted-details', [SupplierController::class, 'getUnprintedDetails']);
    Route::get('/suppliers/{supplierCode}/unprinted-details2', [SupplierController::class, 'getUnprintedDetails2']);
    //Day Process
    Route::post('/sales/process-day', [SalesEntryController::class, 'processDay']);
    Route::post('/sales/day-report-email', [SalesEntryController::class, 'emailDayReport']);

    //loan section
    Route::get('/customers-loans/detailed-report', [CustomersLoanController::class, 'detailedReport']);
    Route::get('/customers-loans/data', [CustomersLoanController::class, 'getInitialData']); // NEW: For Customers, GRN Codes
    Route::get('/customers-loans/index', [CustomersLoanController::class, 'index']); // Get today's loans

    // Loan CRUD (using the existing methods)
    Route::post('/customers-loans', [CustomersLoanController::class, 'store']);
    // Note: React will use POST with _method=PUT to hit this route
    Route::post('/customers-loans/{id}', [CustomersLoanController::class, 'updateApi']);
    Route::delete('/customers-loans/{id}', [CustomersLoanController::class, 'destroy']);

    // Utility Endpoints
    Route::get('/customers/{customerId}/loans-total', [CustomersLoanController::class, 'getTotalLoanAmount']);
    Route::get('/farmers/{supplierCode}/loans-total', [CustomersLoanController::class, 'getFarmerTotalLoanAmount']);
    Route::post('/farmers/{supplierCode}/settle-loans', [CustomersLoanController::class, 'settleFarmerLoans']);
    Route::get('/customers-loans-total-by-name', [CustomersLoanController::class, 'getTotalLoanAmountByName']);
    Route::post('/settings/updateBalance', [CustomersLoanController::class, 'updateBalance']); // Assuming you'll add this method
    Route::get('/api/grn-entry/{code}', [CustomersLoanController::class, 'getGrnEntry']); // NEW: For item code autofill
    Route::get('/api/all-bill-nos', [CustomersLoanController::class, 'getAllBillNos']); // NEW: For bill no dropdown
    Route::put('/customers-loans/{id}', [CustomersLoanController::class, 'update']);

    //loans
    Route::post('/loan-report-results', [CustomersLoanController::class, 'getLoanReportData']);
    //update given amount
    Route::get('/sales/customer/given-amount/{customerCode}', function ($customerCode) {
        // Get the latest given_amount for this customer
        $latestSale = \App\Models\Sale::where('customer_code', $customerCode)
            ->whereNotNull('given_amount')
            ->orderBy('updated_at', 'desc')
            ->first();

        return response()->json([
            'success' => true,
            'given_amount' => $latestSale ? $latestSale->given_amount : null
        ]);
    });
    Route::middleware('auth:sanctum')->get('/supplier-report', [ReportController::class, 'getSupplierReport']);
});
//printed sales report
Route::get('/sales-report/printed', [ReportController::class, 'getPrintedReport']);
//update te supplier
Route::put('/sales/{id}/update-supplier', [SupplierController::class, 'updateSupplier']);
//tore 2 metod
Route::post('/suppliers/advance', [SupplierController::class, 'store2']);
Route::post('/suppliers/hire', [SupplierController::class, 'updateHire']);
Route::get('/suppliers/bill/{billNo}/charges', [SupplierController::class, 'billCharges']);
Route::put('/suppliers/bill/{billNo}/hire', [SupplierController::class, 'updateBillHire']);
Route::get('/suppliers/search-by-code/{code}', [SupplierController::class, 'getByCode']);
//NEW SALES REPORT
Route::get('/reports/sales-summary', [ReportController::class, 'getSalesSummary']);
Route::get('/reports/bill-details/{billNo}/{customerCode}', [ReportController::class, 'getBillDetails']);
//new farmer report
// FARMER (SUPPLIER) REPORT ROUTES
Route::get('/reports/farmers-summary', [ReportController::class, 'getFarmersSummary']);
Route::get('/reports/farmer-bill-details/{billNo}/{supplierCode}', [ReportController::class, 'getFarmerBillDetails']);
//add or create a customer record
Route::post('/customers/check-or-create', [CustomerController::class, 'checkOrCreate']);
//validation
Route::get('/customers/check-short-name/{short_name}', [CustomerController::class, 'checkShortName']);
//bill preview
Route::get('/public/bill/{token}', [SalesEntryController::class, 'viewPublicBill']);
//dob report
Route::get('/suppliers-report', [SupplierController::class, 'dobreport']);
//update supplier
Route::post('/suppliers/update-phone', [SupplierController::class, 'updatePhone']);
Route::post('/suppliers/resend-sms', [SupplierController::class, 'resendSupplierSMS']);
//supplier bill links
Route::get('/public/supplier-bill/{token}', function ($token) {
    return DB::table('supplier_bill_links')->where('token', $token)->first();
});
// Supplier Loan Routes
Route::prefix('supplier-loan')->group(function () {
    Route::post('/', [App\Http\Controllers\SupplierLoanController::class, 'store']);
    Route::get('/supplier/{code}', [App\Http\Controllers\SupplierLoanController::class, 'getBySupplier']);
    Route::get('/supplier/{code}/total', [App\Http\Controllers\SupplierLoanController::class, 'getTotalLoan']);
    Route::get('/bill/{billNo}', [App\Http\Controllers\SupplierLoanController::class, 'getByBillNo']);
    Route::put('/{id}', [App\Http\Controllers\SupplierLoanController::class, 'update']);
    Route::delete('/{id}', [App\Http\Controllers\SupplierLoanController::class, 'destroy']);
});
//farmenrs loan
Route::get('/farmer-loans/data', [FarmerLoanController::class, 'getTodayLoans']);
Route::post('/farmer-loans', [FarmerLoanController::class, 'store']);
Route::get('/farmer-loans/balance/{code}', [FarmerLoanController::class, 'getFarmerBalance']);
Route::get('/supplier-loan/search', [SupplierLoanController::class, 'findLoan']);
Route::get('/supplier-loans/report', [SupplierLoanController::class, 'getReport']);
Route::post('/suppliers/delete-loan-record', [SupplierLoanController::class, 'deleteLoanRecord']);
//bulk update in sales entry page
Route::post('/sales/bulk-update-customer', [SalesEntryController::class, 'bulkUpdateCustomer']);
Route::post('/sales/bulk-update-supplier', [SalesEntryController::class, 'bulkUpdateSupplier']);
//kuliya private function
Route::post('/sales/calculate-kuliya', [SalesEntryController::class, 'calculateKuliyaApi']);

