<?php

namespace App\Http\Controllers;

use App\Models\CustomerCheque;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Accounts -> Cheques: a record of customer cheques. Customer balances are not changed.
 * A cheque is entered with its customer, dates and amount; its status is set later from the tables
 * (updateStatus) and never changed by the entry form.
 */
class CustomerChequeController extends Controller
{
    /** Every cheque, latest cheque date first, and the customer codes offered while typing. */
    public function index()
    {
        $this->requireTable();

        return response()->json([
            'cheques' => CustomerCheque::orderByDesc('cheque_date')->orderByDesc('id')->get(),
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

    /** Status a cheque can have: get cash, deposited to bank, given to someone, then (after a deposit) credited / returned. */
    private const STATUSES = ['cash', 'bank', 'given', 'credited', 'returned'];

    /**
     * Status of a cheque, set from the tables. Empty (not chosen) keeps it on the Cheques page,
     * any other status puts it in the Cheque List. "given" needs the name of the person; credited
     * and returned are for a cheque deposited to the bank or given to someone. A given cheque keeps
     * the person's name when it is credited / returned (the list shows both); other statuses clear it.
     */
    public function updateStatus(Request $request, int $id)
    {
        $this->requireTable();
        $cheque = CustomerCheque::findOrFail($id);
        $data = $request->validate([
            'payment_option' => ['present', 'nullable', Rule::in(self::STATUSES)],
            'given_to'       => 'nullable|string|max:255|required_if:payment_option,given',
        ], ['given_to.required_if' => 'Enter the name of the person the cheque was given to.']);

        $status = $data['payment_option'];
        $from = $cheque->payment_option;
        // Given to someone and credited / returned in one step (Cheques page): the name comes with it
        $givenNow = in_array($status, ['credited', 'returned'], true) && trim((string) ($data['given_to'] ?? '')) !== '';
        if (in_array($status, ['credited', 'returned'], true) && !$givenNow && !in_array($from, ['bank', 'given', 'credited', 'returned'], true)) {
            return response()->json(['message' => 'Only a cheque deposited to the bank or given to someone can be marked credited or returned.'], 422);
        }
        $changes = ['payment_option' => $status];
        if ($status === 'given' || $givenNow) {
            $changes['given_to'] = trim($data['given_to']);
        } elseif (!in_array($status, ['credited', 'returned'], true) || $from === 'bank') {
            // Not chosen / cash / bank, or credited after a bank deposit: no one was given the cheque
            $changes['given_to'] = null;
        }
        $cheque->update($changes);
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
