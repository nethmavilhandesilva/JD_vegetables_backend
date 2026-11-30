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
}
