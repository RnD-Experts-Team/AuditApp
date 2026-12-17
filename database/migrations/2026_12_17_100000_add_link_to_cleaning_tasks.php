<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An optional reference link on a cleaning task: an SOP page, a how-to video,
 * a supplier's instructions. One link per task, not per store — the same job
 * is explained the same way everywhere it runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cleaning_tasks', function (Blueprint $table) {
            $table->string('link', 2048)->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('cleaning_tasks', function (Blueprint $table) {
            $table->dropColumn('link');
        });
    }
};
