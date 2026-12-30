<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each work order keeps the stage the production team tapped on it (antrean, produksi, pengantaran), so the order's
 * production list shows every work order's own progress instead of the order's stage.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('work_orders', 'stage')) {
            Schema::table('work_orders', function (Blueprint $table): void {
                $table->string('stage', 20)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('work_orders', fn (Blueprint $table) => $table->dropColumn('stage'));
    }
};
