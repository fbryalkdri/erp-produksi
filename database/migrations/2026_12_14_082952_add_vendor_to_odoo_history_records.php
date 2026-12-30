<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('odoo_history_records', function (Blueprint $table): void {
            $table->foreignId('vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('odoo_history_records', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('vendor_id');
        });
    }
};
