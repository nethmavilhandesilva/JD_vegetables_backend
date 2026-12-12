<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Money paid to suppliers for their printed bills (supplier_bill_settlements), same method as the
 * customer bills: a bill is settled when the payments cover its net total, or when it was closed
 * with less. A payment without a bill is kept for the supplier and used when bills are settled.
 */
class SupplierSettlements
{
    public const TABLE = 'supplier_bill_settlements';

    /** Payments by supplier code, oldest first. */
    public function rows(?string $code = null): Collection
    {
        if (!Schema::hasTable(self::TABLE)) {
            return collect();
        }
        return DB::table(self::TABLE)
            ->when($code !== null, fn ($q) => $q->where('supplier_code', strtoupper(trim($code))))
            ->orderBy('paid_date')->orderBy('id')->get()
            ->map(function ($r) {
                $r->amount = (float) $r->amount;
                $r->adjustment = (float) $r->adjustment;
                $r->closes_bill = (bool) $r->closes_bill;
                $r->from_credit = (bool) $r->from_credit;
                return $r;
            })
            ->groupBy('supplier_code');
    }

    /**
     * Add what was paid and what is left to one supplier's bills ([bill_no, net, ...]; bill_no null or
     * '' = not printed yet, always open). Returns [bills, paid amount not used yet, its rows].
     */
    public function apply(array $bills, Collection $rows): array
    {
        $known = array_filter(array_map(fn ($b) => (string) $b['bill_no'], $bills), fn ($n) => $n !== '');
        // A bill number that no longer exists (printing undone): its payment is money to use again
        [$onBills, $loose] = $rows->partition(fn ($r) => in_array((string) $r->bill_no, $known, true));
        $byBill = $onBills->groupBy('bill_no');
        $loose = $loose->reject(fn ($r) => $r->from_credit || $r->amount == 0.0)->values();
        $unused = max(0, $loose->sum('amount') - $onBills->where('from_credit', true)->sum('amount'));

        foreach ($bills as $i => $b) {
            $no = (string) $b['bill_no'];
            $own = $no === '' ? collect() : $byBill->get($no, collect());
            $net = round((float) $b['net'], 2);
            $paid = round((float) $own->sum('amount'), 2);
            $left = round($net - $paid - (float) $own->sum('adjustment'), 2);
            $settled = $no !== '' && ($own->contains('closes_bill', true) || abs($net) < 0.01 || ($net > 0 && $left < 0.01));
            $bills[$i] += [
                'paid' => $paid,
                'settled' => $settled,
                'balance' => $settled ? 0.0 : $left,
                'short' => $settled ? max(0.0, round($net - $paid, 2)) : 0.0, // closed with less than the bill
                'settlements' => $own->values()->all(),
            ];
        }
        return [$bills, round($unused, 2), $loose->all()];
    }

    /**
     * Pay bills: one ($billNo) or every open printed bill of the supplier ($billNo null), oldest first.
     * $cash: new money; $credit: taken from the paid amount not used yet; $closes: settled even if it
     * is less than the balance; $adjustment (one bill only): balance changed by hand.
     */
    public function pay(string $code, array $bills, float $unused, ?string $billNo, float $cash, float $credit, bool $closes, float $adjustment, string $date, ?string $note): int
    {
        $open = collect($bills)->filter(fn ($b) => (string) $b['bill_no'] !== '' && !$b['settled']
            && ($billNo === null || (string) $b['bill_no'] === $billNo))
            ->sortBy([['date', 'asc'], ['bill_no', 'asc']])->values();
        if ($open->isEmpty()) {
            $this->refuse($billNo === null ? 'There are no printed bills to settle.' : 'This bill is already settled.');
        }
        $paying = round($cash + $credit, 2);
        $owed = round((float) $open->sum('balance'), 2);
        if ($credit > $unused + 0.009) {
            $this->refuse('The paid amount available is only Rs. ' . number_format($unused, 2) . '.');
        }
        if ($paying > max(0, $owed) + 0.009) {
            $this->refuse('The balance is only Rs. ' . number_format($owed, 2) . '.');
        }
        if ($paying <= 0 && ($billNo === null || $adjustment == 0.0)) {
            $this->refuse('Enter the amount paid.');
        }
        $all = $closes || ($paying > 0 && $paying >= $owed - 0.009);

        // Settling everything also uses up the bills where the advance and hire are more than the total
        $pool = $paying + ($all ? -(float) $open->where('balance', '<', 0)->sum('balance') : 0);
        $rows = [];
        foreach ($open as $b) {
            $balance = (float) $b['balance'];
            if ($balance < 0) {
                if ($all) $rows[] = $this->row($b, $balance, false, true);
                continue;
            }
            $share = round(min($pool, $balance), 2);
            $pool = round($pool - $share, 2);
            $closed = $all || $share >= $balance - 0.009;
            $fromCredit = round(min($credit, $share), 2);
            $credit = round($credit - $fromCredit, 2);
            $new = round($share - $fromCredit, 2);
            if ($fromCredit > 0) $rows[] = $this->row($b, $fromCredit, true, $closed && $new <= 0);
            if ($new > 0 || ($fromCredit <= 0 && ($closed || $adjustment != 0.0))) $rows[] = $this->row($b, $new, false, $closed);
        }
        if ($adjustment != 0.0 && $billNo !== null) {
            $rows[array_key_last($rows)]['adjustment'] = $adjustment;
        }
        $this->insert($code, $rows, $date, $note);
        return count($rows);
    }

    /** Money given to the supplier without a bill; used first when bills are settled. */
    public function keep(string $code, float $amount, string $date, ?string $note): void
    {
        if ($amount <= 0) {
            $this->refuse('Enter the amount paid.');
        }
        $this->insert($code, [['bill_no' => null, 'bill_date' => null, 'amount' => $amount, 'from_credit' => 0, 'closes_bill' => 0, 'adjustment' => 0]], $date, $note);
    }

    /** Remove a payment entered by mistake, with the other bills paid by the same payment. */
    public function remove(int $id): void
    {
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        if ($row) {
            DB::table(self::TABLE)->where($row->batch ? ['batch' => $row->batch] : ['id' => $id])->delete();
        }
    }

    private function row(array $bill, float $amount, bool $fromCredit, bool $closes): array
    {
        return ['bill_no' => (string) $bill['bill_no'], 'bill_date' => $bill['date'] ? substr((string) $bill['date'], 0, 10) : null,
            'amount' => $amount, 'from_credit' => $fromCredit ? 1 : 0, 'closes_bill' => $closes ? 1 : 0, 'adjustment' => 0];
    }

    private function insert(string $code, array $rows, string $date, ?string $note): void
    {
        $common = ['supplier_code' => strtoupper(trim($code)), 'paid_date' => substr($date, 0, 10), 'note' => $note,
            'batch' => count($rows) > 1 ? (string) Str::uuid() : null, 'created_at' => now(), 'updated_at' => now()];
        DB::table(self::TABLE)->insert(array_map(fn ($r) => $r + $common, $rows));
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['amount' => $message]);
    }
}
