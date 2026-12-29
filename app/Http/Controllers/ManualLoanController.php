<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Loans typed in by hand, and the money received for them:
 *  - customers (Master Files > Old Customer Loans, and Accounts > Customers): customer_manual_loans,
 *    payments in customer_bill_settlements with bill_key "loan|{id}" (so Accounts shows the same loans)
 *  - suppliers (Accounts > Suppliers > Supplier Loans): supplier_manual_loans,
 *    payments in supplier_manual_loan_settlements
 * A loan is settled when the money received covers it, or when it was closed with less.
 */
class ManualLoanController extends Controller
{
    // ---------- customers ----------

    public function customerLoans()
    {
        $this->requireCustomerTables();
        $payments = DB::table('customer_bill_settlements')->where('bill_key', 'like', 'loan|%')
            ->orderBy('received_date')->orderBy('id')->get()->groupBy('bill_key');
        $names = DB::table('customers')->get(['short_name', 'name'])
            ->mapWithKeys(fn ($c) => [strtoupper(trim((string) $c->short_name)) => $c->name]);

        $loans = DB::table('customer_manual_loans')->orderByDesc('loan_date')->orderByDesc('id')->get()
            ->map(fn ($l) => $this->loanRow($l, $l->customer_code, $l->ref_no, $names, $payments->get('loan|' . $l->id, collect()), 'closes_bill')
                + ['source' => $l->source ?? null]);

        return response()->json(['loans' => $loans, 'codes' => $this->codes($names)]);
    }

    public function storeCustomerLoan(Request $request)
    {
        $data = $request->validate([
            'customer_code'   => 'required|string|max:50',
            'loan_date'       => 'required|date',
            'ref_no'          => 'nullable|string|max:50',
            'amount'          => 'required|numeric|gt:0',
            'received_amount' => 'nullable|numeric|min:0|lte:amount',
            'note'            => 'nullable|string|max:255',
            'worker_name'     => 'nullable|string|max:100',
            'source'          => 'nullable|in:page,accounts', // where it was typed in
        ], ['received_amount.lte' => 'The received amount cannot be more than the loan amount.']);
        $this->requireCustomerTables();
        $worker = $this->workerColumn($data);
        if (!empty($data['source']) && Schema::hasColumn('customer_manual_loans', 'source')) {
            $worker['source'] = $data['source'];
        }

        $code = strtoupper(trim($data['customer_code']));
        $date = substr($data['loan_date'], 0, 10);
        $id = DB::transaction(function () use ($data, $code, $date, $worker) {
            $id = DB::table('customer_manual_loans')->insertGetId($worker + [
                'customer_code' => $code,
                'loan_date'     => $date,
                'ref_no'        => trim((string) ($data['ref_no'] ?? '')) ?: null,
                'amount'        => round((float) $data['amount'], 2),
                'note'          => trim((string) ($data['note'] ?? '')) ?: null,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
            $received = round((float) ($data['received_amount'] ?? 0), 2);
            if ($received > 0) {
                $loan = DB::table('customer_manual_loans')->where('id', $id)->first();
                $this->insertCustomerPayment($loan, $received, $date, null, false);
            }
            return $id;
        });

        return response()->json(['id' => $id, 'customer_code' => $code], 201);
    }

    /** Older loans with no known origin: say which belong to the Old Customer Loans page. Known ones are not changed. */
    public function setCustomerLoanSource(Request $request)
    {
        $data = $request->validate([
            'ids'    => 'required|array|min:1',
            'ids.*'  => 'integer',
            'source' => 'required|in:page,accounts',
        ]);
        $this->requireCustomerTables();
        abort_unless(Schema::hasColumn('customer_manual_loans', 'source'), 500, 'Import database/sql/2026_12_14_customer_loan_source.sql first.');
        $changed = DB::table('customer_manual_loans')->whereIn('id', $data['ids'])->whereNull('source')->update(['source' => $data['source']]);

        return response()->json(['changed' => $changed]);
    }

    /** Change a customer loan (date, ref no, worker, amount). Money already received for it is kept. */
    public function updateCustomerLoan(Request $request, int $id)
    {
        $data = $request->validate([
            'loan_date'   => 'required|date',
            'ref_no'      => 'nullable|string|max:50',
            'worker_name' => 'nullable|string|max:100',
            'amount'      => 'required|numeric|gt:0',
        ]);
        $this->requireCustomerTables();
        $worker = $this->workerColumn($data);

        DB::transaction(function () use ($data, $id, $worker) {
            $loan = DB::table('customer_manual_loans')->where('id', $id)->lockForUpdate()->first();
            abort_if(!$loan, 404, 'Loan not found.');
            $payments = DB::table('customer_bill_settlements')->where('bill_key', 'loan|' . $id);
            $amount = round((float) $data['amount'], 2);
            $received = round((float) (clone $payments)->sum('amount'), 2);
            if ($amount < $received) {
                throw ValidationException::withMessages(['amount' => 'Rs. ' . number_format($received, 2) . ' is already received for this loan. The amount cannot be less.']);
            }
            $date = substr($data['loan_date'], 0, 10);
            $ref = trim((string) ($data['ref_no'] ?? '')) ?: null;
            DB::table('customer_manual_loans')->where('id', $id)
                ->update($worker + ['loan_date' => $date, 'ref_no' => $ref, 'amount' => $amount, 'updated_at' => now()]);
            // A settled loan made bigger has a balance again
            $reopen = $amount > round((float) $loan->amount, 2) ? ['closes_bill' => 0] : [];
            $payments->update($reopen + ['bill_no' => $ref, 'bill_date' => $date]);
        });

        return response()->json(['saved' => true]);
    }

    public function settleCustomerLoan(Request $request, int $id)
    {
        $data = $this->validatedPayment($request);
        $this->requireCustomerTables();

        DB::transaction(function () use ($data, $id) {
            $loan = DB::table('customer_manual_loans')->where('id', $id)->lockForUpdate()->first();
            abort_if(!$loan, 404, 'Loan not found.');
            $payments = DB::table('customer_bill_settlements')->where('bill_key', 'loan|' . $id)->get();
            $closes = $this->checkPayment($loan, $payments, 'closes_bill', $data);
            $this->insertCustomerPayment($loan, $data['amount'], $data['received_date'], $data['note'] ?? null, $closes);
        });

        return response()->json(['saved' => true], 201);
    }

    /** Remove a customer loan typed in by mistake, with the payments saved against it (and their cheques). */
    public function destroyCustomerLoan(int $id)
    {
        $this->requireCustomerTables();
        $chequesDeleted = DB::transaction(function () use ($id) {
            $payments = DB::table('customer_bill_settlements')->where('bill_key', 'loan|' . $id)->lockForUpdate()->get();
            $count = \App\Models\CustomerCheque::deleteForSettlements($payments);
            DB::table('customer_bill_settlements')->where('bill_key', 'loan|' . $id)->delete();
            DB::table('customer_manual_loans')->where('id', $id)->delete();
            return $count;
        });
        return response()->json(['deleted' => true, 'cheques_deleted' => $chequesDeleted]);
    }

    /** worker_name to save; nothing while the column is missing, unless a name was typed. */
    private function workerColumn(array $data): array
    {
        $name = trim((string) ($data['worker_name'] ?? '')) ?: null;
        if (!Schema::hasColumn('customer_manual_loans', 'worker_name')) {
            abort_if($name !== null, 500, 'Import database/sql/2026_12_13_customer_loan_worker_name.sql first.');
            return [];
        }
        return array_key_exists('worker_name', $data) ? ['worker_name' => $name] : [];
    }

    private function insertCustomerPayment(object $loan, $amount, string $date, ?string $note, bool $closes): void
    {
        DB::table('customer_bill_settlements')->insert([
            'customer_code' => strtoupper(trim((string) $loan->customer_code)),
            'bill_key'      => 'loan|' . $loan->id,
            'bill_no'       => $loan->ref_no,
            'bill_date'     => substr((string) $loan->loan_date, 0, 10),
            'amount'        => round((float) $amount, 2),
            'received_date' => substr($date, 0, 10),
            'note'          => $note,
            'from_credit'   => 0,
            'closes_bill'   => $closes ? 1 : 0,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
    }

    // ---------- suppliers ----------

    public function supplierLoans()
    {
        $this->requireSupplierTables();
        $payments = DB::table('supplier_manual_loan_settlements')
            ->orderBy('received_date')->orderBy('id')->get()->groupBy('loan_id');
        $names = DB::table('suppliers')->get(['code', 'name'])
            ->mapWithKeys(fn ($s) => [strtoupper(trim((string) $s->code)) => $s->name]);

        $loans = DB::table('supplier_manual_loans')->orderByDesc('loan_date')->orderByDesc('id')->get()
            ->map(fn ($l) => $this->loanRow($l, $l->supplier_code, $l->bill_no, $names, $payments->get($l->id, collect()), 'closes_loan'));

        return response()->json(['loans' => $loans, 'codes' => $this->codes($names)]);
    }

    public function storeSupplierLoan(Request $request)
    {
        $data = $request->validate([
            'supplier_code'   => 'required|string|max:50',
            'loan_date'       => 'required|date',
            'bill_no'         => 'nullable|string|max:50',
            'amount'          => 'required|numeric|gt:0',
            'received_amount' => 'nullable|numeric|min:0|lte:amount',
        ], ['received_amount.lte' => 'The received amount cannot be more than the loan amount.']);
        $this->requireSupplierTables();

        $code = strtoupper(trim($data['supplier_code']));
        $date = substr($data['loan_date'], 0, 10);
        $id = DB::transaction(function () use ($data, $code, $date) {
            $id = DB::table('supplier_manual_loans')->insertGetId([
                'supplier_code' => $code,
                'loan_date'     => $date,
                'bill_no'       => trim((string) ($data['bill_no'] ?? '')) ?: null,
                'amount'        => round((float) $data['amount'], 2),
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
            $received = round((float) ($data['received_amount'] ?? 0), 2);
            if ($received > 0) {
                $this->insertSupplierPayment($id, $received, $date, null, false);
            }
            return $id;
        });

        return response()->json(['id' => $id, 'supplier_code' => $code], 201);
    }

    public function settleSupplierLoan(Request $request, int $id)
    {
        $data = $this->validatedPayment($request);
        $this->requireSupplierTables();

        DB::transaction(function () use ($data, $id) {
            $loan = DB::table('supplier_manual_loans')->where('id', $id)->lockForUpdate()->first();
            abort_if(!$loan, 404, 'Loan not found.');
            $payments = DB::table('supplier_manual_loan_settlements')->where('loan_id', $id)->get();
            $closes = $this->checkPayment($loan, $payments, 'closes_loan', $data);
            $this->insertSupplierPayment($id, $data['amount'], $data['received_date'], $data['note'] ?? null, $closes);
        });

        return response()->json(['saved' => true], 201);
    }

    public function destroySupplierLoan(int $id)
    {
        $this->requireSupplierTables();
        DB::transaction(function () use ($id) {
            DB::table('supplier_manual_loan_settlements')->where('loan_id', $id)->delete();
            DB::table('supplier_manual_loans')->where('id', $id)->delete();
        });
        return response()->json(['deleted' => true]);
    }

    /** Remove a supplier loan payment entered by mistake. */
    public function destroySupplierPayment(int $id)
    {
        $this->requireSupplierTables();
        DB::table('supplier_manual_loan_settlements')->where('id', $id)->delete();
        return response()->json(['deleted' => true]);
    }

    private function insertSupplierPayment(int $loanId, $amount, string $date, ?string $note, bool $closes): void
    {
        DB::table('supplier_manual_loan_settlements')->insert([
            'loan_id'       => $loanId,
            'amount'        => round((float) $amount, 2),
            'received_date' => substr($date, 0, 10),
            'note'          => $note,
            'closes_loan'   => $closes ? 1 : 0,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
    }

    // ---------- shared ----------

    private function validatedPayment(Request $request): array
    {
        return $request->validate([
            'amount'        => 'required|numeric|min:0.01',
            'received_date' => 'required|date',
            'note'          => 'nullable|string|max:255',
            'closes_loan'   => 'nullable|boolean', // settle fully although less than the balance was received
        ]);
    }

    /** Refuse payments on a settled loan or above its balance. Returns whether this payment closes the loan. */
    private function checkPayment(object $loan, $payments, string $closesColumn, array $data): bool
    {
        // adjustment: balance changed by hand in Accounts (customer loans only)
        $balance = round((float) $loan->amount - (float) $payments->sum('amount') - (float) $payments->sum('adjustment'), 2);
        if ($balance <= 0 || $payments->contains(fn ($p) => (bool) $p->{$closesColumn})) {
            throw ValidationException::withMessages(['amount' => 'This loan is already settled.']);
        }
        $amount = round((float) $data['amount'], 2);
        if ($amount > $balance) {
            throw ValidationException::withMessages(['amount' => 'The balance of this loan is only Rs. ' . number_format($balance, 2) . '.']);
        }
        return $amount >= $balance || !empty($data['closes_loan']);
    }

    private function loanRow(object $loan, $code, $billNo, $names, $payments, string $closesColumn): array
    {
        $code = strtoupper(trim((string) $code));
        $amount = round((float) $loan->amount, 2);
        $received = round((float) $payments->sum('amount'), 2);
        $adjusted = round((float) $payments->sum('adjustment'), 2); // balance changed by hand in Accounts
        $settled = $received + $adjusted >= $amount || $payments->contains(fn ($p) => (bool) $p->{$closesColumn});

        return [
            'id'       => $loan->id,
            'code'     => $code,
            'name'     => $names[$code] ?? null,
            'date'     => substr((string) $loan->loan_date, 0, 10),
            'bill_no'  => $billNo,
            'amount'   => $amount,
            'received' => $received,
            'balance'  => $settled ? 0.0 : round($amount - $received - $adjusted, 2),
            'short'    => $settled ? max(0.0, round($amount - $received, 2)) : 0.0, // closed with less than the loan
            'settled'  => $settled,
            'payments' => $payments->map(fn ($p) => [
                'id'     => $p->id,
                'amount' => (float) $p->amount,
                'date'   => substr((string) $p->received_date, 0, 10),
                'note'   => $p->note,
            ])->values(),
        ];
    }

    /** Codes offered while typing; numeric codes become int array keys in PHP, so cast them back. */
    private function codes($names)
    {
        return $names->map(fn ($name, $code) => ['code' => (string) $code, 'name' => $name])
            ->filter(fn ($c) => $c['code'] !== '')->sortBy('code', SORT_STRING)->values();
    }

    private function requireCustomerTables(): void
    {
        abort_unless(Schema::hasTable('customer_manual_loans'), 500, 'Import database/sql/2026_11_27_customer_manual_loans.sql first.');
        abort_unless(Schema::hasTable('customer_bill_settlements'), 500, 'Import database/sql/2026_11_25_customer_bill_settlements.sql first.');
        abort_unless(Schema::hasColumns('customer_bill_settlements', ['closes_bill', 'from_credit']), 500, 'Import database/sql/2026_11_26_customer_bill_settlements_flags.sql first.');
    }

    private function requireSupplierTables(): void
    {
        abort_unless(
            Schema::hasTable('supplier_manual_loans') && Schema::hasTable('supplier_manual_loan_settlements'),
            500,
            'Import database/sql/2026_11_30_supplier_manual_loans.sql first.'
        );
    }
}
