<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who is SUPPOSED to do a task — the store manager's plan, made the day before.
 *
 * Deliberately separate from cleaning_completions, which records who actually
 * did it. The two answer different questions and must be able to disagree:
 * the assignment is advisory, so anyone may complete the task and the plan is
 * left standing, which is exactly what makes the difference visible.
 *
 * Same key as a completion — (task, store, period_start) — plus the employee,
 * so a task assigned to three people is three rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cleaning_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cleaning_task_id')->constrained('cleaning_tasks')->cascadeOnDelete();
            $table->unsignedBigInteger('store_id');

            // The task's own period, the same value a completion stores.
            $table->date('period_start');

            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('assigned_by_user_id')->nullable();
            $table->timestamps();

            $table->unique(
                ['cleaning_task_id', 'store_id', 'period_start', 'employee_id'],
                'casg_unique'
            );
            $table->index(['store_id', 'period_start'], 'casg_store_period_idx');

            $table->foreign('store_id')->references('id')->on('stores')->cascadeOnDelete();
            $table->foreign('employee_id')->references('id')->on('employees')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cleaning_assignments');
    }
};
