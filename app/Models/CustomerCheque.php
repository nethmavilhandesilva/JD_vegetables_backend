<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Cheques received from customers, entered from Accounts -> Cheques. */
class CustomerCheque extends Model
{
    protected $table = 'customer_cheques';

    protected $fillable = [
        'customer_code', 'received_date', 'cheque_date', 'amount', 'payment_option', 'given_to',
    ];

    protected $casts = [
        'received_date' => 'date:Y-m-d',
        'cheque_date' => 'date:Y-m-d',
        'amount' => 'float',
    ];

    /**
     * Delete the cheques that were added when customer bills were settled by cheque
     * (Accounts -> Customers, Paid by: Cheque), for these customer_bill_settlements rows.
     * Such a row's note starts with "Cheque YYYY-MM-DD"; its cheque has the same customer,
     * received date, cheque date and amount. Returns how many cheques were deleted.
     */
    public static function deleteForSettlements(iterable $settlements): int
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('customer_cheques')) {
            return 0;
        }
        $deleted = 0;
        foreach ($settlements as $row) {
            if (!empty($row->from_credit) || !preg_match('/^Cheque (\d{4}-\d{2}-\d{2})/', (string) ($row->note ?? ''), $m)) {
                continue;
            }
            $cheque = static::where('customer_code', strtoupper(trim((string) $row->customer_code)))
                ->whereDate('received_date', substr((string) $row->received_date, 0, 10))
                ->whereDate('cheque_date', $m[1])
                ->whereBetween('amount', [round((float) $row->amount, 2) - 0.005, round((float) $row->amount, 2) + 0.005])
                ->orderByDesc('id')
                ->first();
            if ($cheque) {
                $cheque->delete();
                $deleted++;
            }
        }
        return $deleted;
    }
}
