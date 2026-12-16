<?php

namespace App\Http\Controllers\Api\Cleaning;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\Cleaning\CleaningAssignmentService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The assignment grid: the store manager's plan for who does what.
 *
 * Three endpoints and no more, because the grid is one screen. Reading it
 * returns last period's plan as a suggestion when nothing is saved yet; saving
 * replaces it; the CSV is the sheet he sends his shift.
 */
class CleaningAssignmentController extends Controller
{
    public function __construct(private readonly CleaningAssignmentService $assignments)
    {
    }

    /** GET /cleaning/stores/{store_id}/assignments?date=YYYY-MM-DD */
    public function index(Request $request, string $store_id): JsonResponse
    {
        $storeId = $this->resolveStore($request, $store_id);

        return response()->json($this->assignments->grid($storeId, $this->date($request)));
    }

    /** POST /cleaning/stores/{store_id}/assignments */
    public function store(Request $request, string $store_id): JsonResponse
    {
        $storeId = $this->resolveStore($request, $store_id);

        $v = $request->validate([
            'date'                   => ['nullable', 'date'],
            'tasks'                  => ['required', 'array'],
            'tasks.*.task_id'        => ['required', 'integer'],
            'tasks.*.employee_ids'   => ['present', 'array'],
            'tasks.*.employee_ids.*' => ['integer'],
        ]);

        $byTask = [];
        foreach ($v['tasks'] as $row) {
            $byTask[(int) $row['task_id']] = $row['employee_ids'];
        }

        $date = $this->date($request);
        $this->assignments->save($storeId, $date, $byTask, $request->user()?->id);

        return response()->json($this->assignments->grid($storeId, $date));
    }

    /**
     * GET /cleaning/stores/{store_id}/assignments/csv?date=YYYY-MM-DD
     *
     * Streamed with a BOM so Excel opens it without being told what it is —
     * the manager's next step is to open this, not to parse it.
     */
    public function csv(Request $request, string $store_id): StreamedResponse
    {
        $storeId = $this->resolveStore($request, $store_id);
        $date    = $this->date($request);
        $rows    = $this->assignments->csvRows($storeId, $date);

        $filename = 'cleaning_assignments_' . $date->toDateString() . '.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    // ── internals ──

    /**
     * Defaults to today, so the client may simply omit it.
     *
     * input(), not query(): the grid is READ with ?date=… and SAVED with the
     * date in the body. Reading only the query string would silently write the
     * manager's plan for tomorrow onto today.
     */
    private function date(Request $request): Carbon
    {
        $date = $request->input('date');

        return $date ? Carbon::parse((string) $date)->startOfDay() : now()->startOfDay();
    }

    private function resolveStore(Request $request, string $store_id): int
    {
        $realStoreId = Store::idFromNumber($store_id);
        abort_if($realStoreId === null, 404, 'Store not found.');

        $user = $request->user();
        if ($user && !$user->canAccessStoreId($realStoreId)) {
            abort(403, 'You cannot access this store.');
        }

        return $realStoreId;
    }
}
