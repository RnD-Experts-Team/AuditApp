<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A written message from an auditor to a store's managers.
        //
        // Its own table rather than a column on `evaluations` because the point
        // of the feature is that NOTHING is said outside the dashboard: a note
        // may be about one task, about a whole evaluation, or about the store
        // in general, and all of them have to stay on the record. A single
        // column would hold one message and lose the one before it.
        Schema::create('cleaning_feedbacks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');

            // Both optional: what the message is ABOUT, if anything specific.
            $table->foreignId('cleaning_task_id')->nullable()
                ->constrained('cleaning_tasks')->nullOnDelete();
            $table->foreignId('evaluation_id')->nullable()
                ->constrained('evaluations')->cascadeOnDelete();

            $table->text('body');
            $table->unsignedBigInteger('created_by')->nullable();   // the auditor
            $table->timestamp('read_at')->nullable();               // manager acknowledged
            $table->unsignedBigInteger('read_by')->nullable();

            $table->timestamps();

            $table->index(['store_id', 'created_at']);
            $table->index(['store_id', 'read_at']);   // the unread badge
            $table->foreign('store_id')->references('id')->on('stores')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cleaning_feedbacks');
    }
};
