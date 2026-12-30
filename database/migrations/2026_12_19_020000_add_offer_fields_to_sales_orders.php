<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A draft order doubles as the quotation: how long the offer holds and whether it was sent, accepted or rejected.
     */
    public function up(): void
    {
        Schema::table('sales_orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('sales_orders', 'valid_until')) {
                $table->date('valid_until')->nullable();
            }
            if (! Schema::hasColumn('sales_orders', 'offer_status')) {
                $table->string('offer_status', 12)->nullable();
            }
            if (! Schema::hasColumn('sales_orders', 'offer_sent_at')) {
                $table->timestamp('offer_sent_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->dropColumn(array_values(array_filter(['valid_until', 'offer_status', 'offer_sent_at'], fn (string $column): bool => Schema::hasColumn('sales_orders', $column))));
        });
    }
};
