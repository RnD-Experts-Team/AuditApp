<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cleaning_completions', function (Blueprint $table) {
            // The deadline that applied AT THE MOMENT this was logged.
            //
            // Lateness could be recomputed from the task's current due_time
            // instead, but then changing that time next month would re-judge
            // everything already done: completions that were on time become
            // late, and reports the stores have already been given quietly
            // change their numbers. Freezing it here is the same thing
            // EvaluationController does with an item's weight, and for the
            // same reason.
            //
            // NULL = the task had no due time, so only the end of the period
            // applied. Every row that exists today is in that state.
            $table->dateTime('due_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cleaning_completions', function (Blueprint $table) {
            $table->dropColumn('due_at');
        });
    }
};
