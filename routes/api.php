<?php

use App\Http\Controllers\Api\AuditController;
use App\Http\Controllers\Api\CameraFormController;
use App\Http\Controllers\Api\CameraReportController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\Cleaning\CleaningAssignmentController;
use App\Http\Controllers\Api\Cleaning\CleaningDueController;
use App\Http\Controllers\Api\Cleaning\CleaningFeedbackController;
use App\Http\Controllers\Api\Cleaning\CleaningMediaUsageController;
use App\Http\Controllers\Api\Cleaning\CleaningPeriodController;
use App\Http\Controllers\Api\Cleaning\CleaningReportController;
use App\Http\Controllers\Api\Cleaning\CleaningSettingController;
use App\Http\Controllers\Api\Cleaning\CleaningTaskController;
use App\Http\Controllers\Api\Cleaning\EvaluationAllocationController;
use App\Http\Controllers\Api\Cleaning\EvaluationController;
use App\Http\Controllers\Api\Cleaning\InspectionItemController;
use App\Http\Controllers\Api\CustomReportController;
use App\Http\Controllers\Api\DoughSauce\DsJudgementController;
use App\Http\Controllers\Api\DoughSauce\DsPlanController;
use App\Http\Controllers\Api\EntityController;
use App\Http\Controllers\Api\ReportDatasetController;
use App\Http\Middleware\AuthTokenStoreScopeMiddleware;
use App\Reports\ReportDatasets;
use Illuminate\Support\Facades\Route;

// Rate limits (AppServiceProvider): `throttle:api` runs ahead of the pizzasys
// call on every route. The camera-report listing and the exports add their own
// tier on top.
Route::middleware([
    'throttle:api',
    AuthTokenStoreScopeMiddleware::class,
])->group(function () {

    Route::get('/audits/ratings-summary/{store_id}/{date_start}/{date_end}', [AuditController::class, 'ratingsSummary']);

    // The report dataset contract, the same in every service: the catalog, and one
    // literal query route per dataset (never a {key} parameter), so each dataset
    // has its own pizzasys auth rule. The body's `stores` are store codes
    // (stores.store); the group's throttle:api still applies on top of api-heavy.
    Route::get('report-datasets', [ReportDatasetController::class, 'catalog']);
    foreach (ReportDatasets::DATASETS as $dataset) {
        Route::post('report-datasets/'.$dataset::KEY.'/query', [ReportDatasetController::class, 'query'])
            ->defaults('dataset', $dataset::KEY)->middleware('throttle:api-heavy');
    }

    Route::apiResource('camera-forms', CameraFormController::class)->except('update');
    Route::post('camera-forms/{camera_form}', [CameraFormController::class, 'update'])->name('camera-forms.update');
    Route::get('camera-reports', [CameraReportController::class, 'index'])->middleware('throttle:api-heavy');
    Route::get('camera-reports/export', [CameraReportController::class, 'export'])->middleware('throttle:api-export');
    // ================================= export functions ==============================
    Route::get('camera-reports/exportExcel', [CameraReportController::class, 'exportExcel'])->middleware('throttle:api-export')->name('camera-reports.exportExcel');
    Route::get('camera-reports/exportImages', [CameraReportController::class, 'exportImages'])->middleware('throttle:api-export')->name('camera-reports.exportImages');

    // ================================= Custom Reports ==============================
    Route::apiResource('custom-reports', CustomReportController::class);
    // ==================================

    Route::apiResource('audits', AuditController::class)
        ->only(['index', 'show']);
    // Route::get('audits/summary/{store_code}/{date}', [AuditController::class, 'summary']);

    Route::apiResource('entities', EntityController::class)
        ->except(['show', 'create', 'edit']);

    Route::apiResource('categories', CategoryController::class)
        ->only(['store', 'update', 'destroy']);

    // ================================= Cleaning Chart =============================
    Route::prefix('cleaning')->group(function () {
        // Unified calendar feed (cleaning + dough). Stores are in the query
        // (stores=a,b): the pizzasys rule must read store_id_sources.query
        // ["stores"] with policy "all".
        Route::get('calendar/feed', \App\Http\Controllers\Api\CalendarFeedController::class)->name('cleaning.calendar.feed');

        // Track 1 — Tasks (auditor/super create; list/show)
        Route::get('tasks', [CleaningTaskController::class, 'index'])->name('cleaning.tasks.index');
        Route::post('tasks', [CleaningTaskController::class, 'store'])->name('cleaning.tasks.store');
        Route::get('tasks/{task}', [CleaningTaskController::class, 'show'])->name('cleaning.tasks.show');
        Route::put('tasks/{task}', [CleaningTaskController::class, 'update'])->name('cleaning.tasks.update');
        Route::delete('tasks/{task}', [CleaningTaskController::class, 'destroy'])->name('cleaning.tasks.destroy');

        // Store-scoped "what's due" — computed on read. Store id in the PATH (must be {store_id}).
        Route::get('stores/{store_id}/dates/{date}/due', [CleaningDueController::class, 'dueOnDate'])->name('cleaning.due.date');
        Route::get('stores/{store_id}/due-range', [CleaningDueController::class, 'dueRange'])->name('cleaning.due.range');

        // Complete / undo a task for a store on a date; per-task history.
        Route::post('stores/{store_id}/tasks/{task}/complete', [CleaningDueController::class, 'complete'])->name('cleaning.tasks.complete');
        Route::post('stores/{store_id}/tasks/{task}/uncomplete', [CleaningDueController::class, 'uncomplete'])->name('cleaning.tasks.uncomplete');
        // "I cannot do this one, and here is why." Open while the task still is:
        // a manager who already knows should not have to wait for the deadline.
        Route::post('stores/{store_id}/tasks/{task}/not-done', [CleaningDueController::class, 'notDone'])->name('cleaning.tasks.not-done');
        // The task itself, as the store that runs it may read it.
        Route::get('stores/{store_id}/tasks/{task}', [CleaningDueController::class, 'showForStore'])->name('cleaning.tasks.show-for-store');
        Route::get('stores/{store_id}/tasks/{task}/history', [CleaningDueController::class, 'history'])->name('cleaning.tasks.history');

        // The manager's plan for who does what. Reading it suggests last
        // period's when nothing is saved yet; the CSV is the sheet he sends
        // his shift, shaped like the spreadsheet this replaced.
        Route::get('stores/{store_id}/assignments', [CleaningAssignmentController::class, 'index'])->name('cleaning.assignments.index');
        Route::post('stores/{store_id}/assignments', [CleaningAssignmentController::class, 'store'])->name('cleaning.assignments.store');
        Route::get('stores/{store_id}/assignments/csv', [CleaningAssignmentController::class, 'csv'])->name('cleaning.assignments.csv');

        // Auditor → store manager feedback. Exists so remarks stop travelling
        // over WhatsApp: written here, delivered in-app, kept on the record.
        Route::get('stores/{store_id}/feedback', [CleaningFeedbackController::class, 'index'])->name('cleaning.feedback.index');
        Route::post('stores/{store_id}/feedback', [CleaningFeedbackController::class, 'store'])->name('cleaning.feedback.store');
        Route::post('feedback/{feedback}/read', [CleaningFeedbackController::class, 'markRead'])->name('cleaning.feedback.read');

        // How much disk the proof files are using, and what compression saved.
        // The numbers behind the retention settings below.
        Route::get('media/usage', CleaningMediaUsageController::class)->name('cleaning.media.usage');

        // Scoring settings — runtime-editable, so the 50/50 balance between the
        // two halves of the score can be retuned without a deploy.
        Route::get('settings', [CleaningSettingController::class, 'index'])->name('cleaning.settings.index');
        Route::put('settings', [CleaningSettingController::class, 'update'])->name('cleaning.settings.update');

        // Selectable periods (accounting calendar) — the client must NOT compute
        // week keys itself; ISO week numbers diverge from accounting ones in 2027.
        Route::get('periods', [CleaningPeriodController::class, 'index'])->name('cleaning.periods.index');

        // Track 2 — Evaluation (auditor/super)
        Route::get('evaluations', [EvaluationController::class, 'index'])->name('cleaning.evaluations.index');
        Route::post('evaluations', [EvaluationController::class, 'upsert'])->name('cleaning.evaluations.upsert');
        Route::post('evaluations/finalize', [EvaluationController::class, 'finalize'])->name('cleaning.evaluations.finalize');
        Route::post('evaluations/reopen', [EvaluationController::class, 'reopen'])->name('cleaning.evaluations.reopen');

        // Absent-task weight allocation (auditor chooses which tasks absorb it)
        Route::get('evaluations/allocations', [EvaluationAllocationController::class, 'index'])->name('cleaning.allocations.index');
        Route::post('evaluations/allocations', [EvaluationAllocationController::class, 'store'])->name('cleaning.allocations.store');
        // One button: the split built on one store, copied to the stores chosen.
        // Send dry_run=true first to preview what will be written and skipped.
        Route::post('evaluations/allocations/copy', [EvaluationAllocationController::class, 'copy'])->name('cleaning.allocations.copy');
        // The undo for that copy: clear the split on many stores in one call.
        // POST, not DELETE — it carries a body and a dry_run preview.
        Route::post('evaluations/allocations/remove', [EvaluationAllocationController::class, 'remove'])->name('cleaning.allocations.remove');
        Route::delete('evaluations/allocations', [EvaluationAllocationController::class, 'destroy'])->name('cleaning.allocations.destroy');

        Route::get('inspection-items', [InspectionItemController::class, 'index'])->name('cleaning.items.index');
        Route::post('inspection-items', [InspectionItemController::class, 'store'])->name('cleaning.items.store');
        Route::put('inspection-items/{inspection_item}', [InspectionItemController::class, 'update'])->name('cleaning.items.update');
        Route::delete('inspection-items/{inspection_item}', [InspectionItemController::class, 'destroy'])->name('cleaning.items.destroy');

        // Reports
        Route::get('reports/csv', [CleaningReportController::class, 'csv'])->middleware('throttle:api-export')->name('cleaning.reports.csv');
        Route::get('reports/data', [CleaningReportController::class, 'data'])->name('cleaning.reports.data');
    });

    // ================================= Dough & Sauce ==============================
    // The frontend fetches sales from LC_PIZZA_DATA and counts from the inventory
    // system directly, and does the arithmetic itself. These endpoints only store
    // and return what a human decided — the buffer, the plan, the weekly
    // judgement — and guard who may decide it.
    //
    // There is no bootstrap/config endpoint: the scoring weights live with the
    // formula that uses them, which is in the client. The one thing the client
    // must NOT work out for itself is the accounting week — ours runs Tuesday to
    // Monday and isoWeek() diverges from it on 2026-12-29 — so every read below
    // carries a `weeks` list, and every period parameter is optional and defaults
    // to the current one. The client never has to know a date to ask for a date.
    // A store-scoped route opens with stores/{store_id} and the module name comes
    // after it — never in front. That is the shape the auth server's rules are
    // written against: it reads route parameters by name into store_context, so
    // putting the store in the same place on every route means each one needs the
    // ordinary rule rather than a special case. {store_id} must be spelled exactly
    // that way.
    Route::prefix('stores/{store_id}/dough-sauce')->group(function () {

        // The daily plan.
        Route::get('plan', [DsPlanController::class, 'show'])->name('dough-sauce.plan.show');
        Route::post('plan', [DsPlanController::class, 'confirm'])->name('dough-sauce.plan.confirm');

        // One store's whole accounting week: plans + judgement + the previous
        // weeks' boundaries the progress figure needs.
        Route::get('week', [DsPlanController::class, 'week'])->name('dough-sauce.week');

        // The weekly judgement — 40% of the score, specialist only. Write only;
        // reads come back with GET /dough-sauce/plans?week_start=.
        Route::put('judgement', [DsJudgementController::class, 'update'])->name('dough-sauce.judgements.update');
    });

    // Not store-scoped — it spans every store the caller can see — so there is no
    // store segment to lead with and the module name starts the path.
    //
    // The specialist's two screens:
    //   ?date=        one day  — who has not confirmed
    //   ?week_start=  one week — the follow-up grid and the report, with the
    //                            judgements folded in
    // The week shape is what keeps that grid at one request instead of one per
    // store.
    Route::get('dough-sauce/plans', [DsPlanController::class, 'index'])->name('dough-sauce.plan.index');
});
