<?php

namespace App\Http\Controllers;

use App\Models\CustomerCheque;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Accounts -> Cheques: a record of customer cheques. Customer balances are not changed.
 * A cheque is entered with its customer, dates and amount; "Cash or Bank" and "Given To" are
 * filled in later from the table (updateStatus), and never changed by the entry form.
 */
class CustomerChequeController extends Controller
{
    /** Every cheque, earliest cheque date first, and the customer codes offered while typing. */
    public function index()
    {
        $this->requireTable();

        return response()->json([
            'cheques' => CustomerCheque::orderBy('cheque_date')->orderBy('id')->get(),
            'customers' => DB::table('customers')->whereNotNull('short_name')->where('short_name', '<>', '')
                ->orderBy('short_name')->get(['short_name', 'name']),
        ]);
    }

    public function store(Request $request)
    {
        $this->requireTable();
        return response()->json(CustomerCheque::create($this->validated($request))->fresh(), 201);
    }

    public function update(Request $request, int $id)
    {
        $this->requireTable();
        $cheque = CustomerCheque::findOrFail($id);
        $cheque->update($this->validated($request));
        return response()->json($cheque->fresh());
    }

    /** "Cash or Bank" and "Given To" of a cheque, changed in the table. Empty clears them. */
    public function updateStatus(Request $request, int $id)
    {
        $this->requireTable();
        $cheque = CustomerCheque::findOrFail($id);
        $data = $request->validate([
            'payment_option' => ['sometimes', 'nullable', Rule::in(['cash', 'bank'])], // get cash / deposit in bank
            'given_to'       => 'sometimes|nullable|string|max:255',
        ]);
        if (array_key_exists('given_to', $data)) {
            $data['given_to'] = trim((string) $data['given_to']) ?: null;
        }
        $cheque->update($data);
        return response()->json($cheque->fresh());
    }

    public function destroy(int $id)
    {
        $this->requireTable();
        CustomerCheque::findOrFail($id)->delete();
        return response()->json(['deleted' => true]);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'customer_code'  => 'required|string|max:50',
            'received_date'  => 'required|date_format:Y-m-d',
            'cheque_date'    => 'required|date_format:Y-m-d',
            'amount'         => 'required|numeric|min:0.01|max:999999999999',
        ]);
        $data['customer_code'] = strtoupper(trim($data['customer_code']));
        $data['amount'] = round((float) $data['amount'], 2);
        return $data;
    }

    private function requireTable(): void
    {
        abort_unless(Schema::hasTable('customer_cheques'), 500, 'Import database/sql/2026_11_30_customer_cheques.sql first.');
        // Until the change is made, a cheque without these two cannot be saved
        $optional = collect(Schema::getColumns('customer_cheques'))->whereIn('name', ['payment_option', 'given_to'])->every(fn ($c) => $c['nullable']);
        abort_unless($optional, 500, 'Import database/sql/2026_12_02_cheques_optional_columns.sql first.');
    }
}
