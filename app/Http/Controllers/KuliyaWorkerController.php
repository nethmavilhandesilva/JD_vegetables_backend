<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Today's Bag Cost window (Master Files): the workers paid from the bag cost (kuliya). Each record is
 * a date, a worker name and an amount, added, changed and deleted one by one.
 */
class KuliyaWorkerController extends Controller
{
    /** GET /kuliya-workers?month=YYYY-MM (default: month of the working date): the month's records, newest first */
    public function index(Request $request)
    {
        $this->requireTable();
        $date = $this->dateOf($request);
        $month = (string) $request->input('month', '');
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $month = substr($date, 0, 7);
        }
        $records = DB::table('kuliya_workers')
            ->whereBetween('work_date', [$month . '-01', date('Y-m-t', strtotime($month . '-01'))])
            ->orderByDesc('work_date')->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn ($w) => $this->row($w));

        // Names offered while typing: used here before, and the Workers list of Accounts
        $names = DB::table('kuliya_workers')->distinct()->pluck('name');
        if (Schema::hasTable('workers')) {
            $names = $names->concat(DB::table('workers')->pluck('name'));
        }
        $names = $names->map(fn ($n) => trim((string) $n))->filter()->unique(fn ($n) => mb_strtoupper($n))->sort()->values();

        return response()->json(['date' => $date, 'month' => $month, 'records' => $records,
            'workers' => $this->workersOn($date), 'names' => $names]);
    }

    /** POST /kuliya-workers { date, name, salary } */
    public function store(Request $request)
    {
        $this->requireTable();
        $data = $this->validated($request);
        $next = (int) DB::table('kuliya_workers')->where('work_date', $data['work_date'])->max('sort_order') + 1;
        $id = DB::table('kuliya_workers')->insertGetId($data + ['sort_order' => $next, 'created_at' => now(), 'updated_at' => now()]);
        return response()->json($this->row(DB::table('kuliya_workers')->find($id)), 201);
    }

    /** PUT /kuliya-workers/{id} { date, name, salary } */
    public function update(Request $request, int $id)
    {
        $this->requireTable();
        $data = $this->validated($request);
        abort_unless(DB::table('kuliya_workers')->where('id', $id)->exists(), 404, 'This record was already deleted.');
        DB::table('kuliya_workers')->where('id', $id)->update($data + ['updated_at' => now()]);
        return response()->json($this->row(DB::table('kuliya_workers')->find($id)));
    }

    /** DELETE /kuliya-workers/{id} */
    public function destroy(int $id)
    {
        $this->requireTable();
        DB::table('kuliya_workers')->where('id', $id)->delete();
        return response()->json(['deleted' => true]);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'date'   => 'required|date_format:Y-m-d',
            'name'   => 'required|string|max:100',
            'salary' => 'required|numeric|min:0|max:99999999',
        ], [
            'date.required'   => 'Enter the date.',
            'name.required'   => 'Enter the worker name.',
            'salary.required' => 'Enter the amount.',
        ]);
        return ['work_date' => $data['date'], 'name' => trim($data['name']), 'salary' => round((float) $data['salary'], 2)];
    }

    private function row(object $w): array
    {
        return ['id' => $w->id, 'date' => substr((string) $w->work_date, 0, 10), 'name' => $w->name, 'salary' => (float) $w->salary];
    }

    private function workersOn(string $date)
    {
        return DB::table('kuliya_workers')->where('work_date', $date)->orderBy('sort_order')->orderBy('id')
            ->get(['name', 'salary'])->map(fn ($w) => ['name' => $w->name, 'salary' => (float) $w->salary])->values();
    }

    private function dateOf(Request $request): string
    {
        $date = (string) $request->input('date', '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return $date;
        }
        $working = substr((string) (Setting::value('value') ?? ''), 0, 10);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $working) ? $working : now()->toDateString();
    }

    private function requireTable(): void
    {
        abort_unless(Schema::hasTable('kuliya_workers'), 500, 'Import database/sql/2026_12_04_kuliya_workers.sql first.');
    }
}
