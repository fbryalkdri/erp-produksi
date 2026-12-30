<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pipeline details for prospects (who handles them, why they were lost, the offer made to them) and a
     * "contacted" mark on repeat-order reminders.
     */
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            if (! Schema::hasColumn('leads', 'pic_id')) {
                $table->foreignId('pic_id')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('leads', 'lost_category')) {
                $table->string('lost_category', 24)->nullable();
            }
            if (! Schema::hasColumn('leads', 'sales_order_id')) {
                $table->foreignId('sales_order_id')->nullable()->constrained()->nullOnDelete();
            }
            if (! Schema::hasColumn('leads', 'won_at')) {
                $table->timestamp('won_at')->nullable();
            }
        });
        Schema::table('repeat_reminders', function (Blueprint $table): void {
            if (! Schema::hasColumn('repeat_reminders', 'contacted_at')) {
                $table->timestamp('contacted_at')->nullable();
                $table->foreignId('contacted_by')->nullable()->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('repeat_reminders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('contacted_by');
            $table->dropColumn('contacted_at');
        });
        Schema::table('leads', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('pic_id');
            $table->dropConstrainedForeignId('sales_order_id');
            $table->dropColumn(['lost_category', 'won_at']);
        });
    }
};
