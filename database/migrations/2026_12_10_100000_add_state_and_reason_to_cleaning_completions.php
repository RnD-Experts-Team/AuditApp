<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The store manager can now say "this was NOT done, and here is why".
 *
 * It lives on the completion row rather than in a table of its own because the
 * key is the same — (task, store, period_start) — so a period can never be both
 * done and declared-not-done. Three things come free from that choice: Undo is
 * the existing delete, switching to done is an update rather than a
 * delete-plus-insert, and the auditor's cell unlocks because a row exists.
 *
 * `state` defaults to 'done', so every row already in the table keeps the exact
 * meaning it had before this migration ran.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cleaning_completions', function (Blueprint $table) {
            // done     = the work was carried out
            // not_done = the manager declared it would not be, with a reason
            $table->string('state', 16)->default('done')->after('store_id');

            // Only set when state = not_done.
            $table->string('reason_code', 32)->nullable()->after('note');
            $table->text('reason_note')->nullable()->after('reason_code');

            // Nothing was carried out on a declared row, so there is no moment
            // to record. Leaving a timestamp there would make "when was this
            // done?" answerable for work that never happened.
            $table->dateTime('completed_at')->nullable()->change();

            // Faster "what did this store declare this period" lookups.
            $table->index(['store_id', 'state'], 'ccomp_store_state_idx');
        });
    }

    public function down(): void
    {
        Schema::table('cleaning_completions', function (Blueprint $table) {
            $table->dropIndex('ccomp_store_state_idx');
            $table->dropColumn(['state', 'reason_code', 'reason_note']);
            $table->dateTime('completed_at')->nullable(false)->change();
        });
    }
};
