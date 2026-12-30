<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Operational spending records who bought the goods and when the supplier shipped them.
     * Columns are added only when missing so the hosting cron can run this more than once.
     */
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('purchase_orders', 'buyer_id')) {
                $table->foreignId('buyer_id')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('purchase_orders', 'shipped_on')) {
                $table->date('shipped_on')->nullable();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table): void {
            if (Schema::hasColumn('purchase_orders', 'buyer_id')) {
                $table->dropConstrainedForeignId('buyer_id');
            }
            if (Schema::hasColumn('purchase_orders', 'shipped_on')) {
                $table->dropColumn('shipped_on');
            }
        });
    }
};
