<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Today's Bag Cost window (Master Files): the workers who share the day's bag cost (kuliya), with
 * each one's salary, saved per day. A day with no list yet starts from the last saved day's names.
 */
class KuliyaWorkerController extends Controller
{
    /** GET /kuliya-workers?date=YYYY-MM-DD (default: the working date) */
    public function index(Request $request)
    {
        $this->requireTable();
        $date = $this->dateOf($request);
        $workers = $this->workersOn($date);
        $copiedFrom = null;
        if ($workers->isEmpty()) {
            $last = DB::table('kuliya_workers')->where('work_date', '<', $date)->max('work_date');
            if ($last) {
                $copiedFrom = substr((string) $last, 0, 10);
                $workers = $this->workersOn($copiedFrom); // names (and salaries) to start from, not saved yet
            }
        }
        return response()->json(['date' => $date, 'workers' => $workers, 'copied_from' => $copiedFrom]);
    }

    /** PUT /kuliya-workers { date, workers: [{ name, salary }] }: replaces that day's list */
    public function save(Request $request)
    {
        $this->requireTable();
        $data = $request->validate([
            'date'              => 'nullable|date_format:Y-m-d',
            'workers'           => 'present|array|max:100',
            'workers.*.name'    => 'required|string|max:100',
            'workers.*.salary'  => 'required|numeric|min:0|max:99999999',
        ], [
            'workers.*.name.required'   => 'Enter the name of every worker (or remove the empty row).',
            'workers.*.salary.required' => 'Enter the salary of every worker.',
        ]);
        $date = $this->dateOf($request);
        DB::transaction(function () use ($data, $date) {
            DB::table('kuliya_workers')->where('work_date', $date)->delete();
            $rows = collect($data['workers'])->values()->map(fn ($w, $i) => [
                'work_date'  => $date,
                'name'       => trim($w['name']),
                'salary'     => round((float) $w['salary'], 2),
                'sort_order' => $i,
                'created_at' => now(),
                'updated_at' => now(),
            ])->all();
            if ($rows) {
                DB::table('kuliya_workers')->insert($rows);
            }
        });
        return response()->json(['date' => $date, 'workers' => $this->workersOn($date), 'copied_from' => null]);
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
