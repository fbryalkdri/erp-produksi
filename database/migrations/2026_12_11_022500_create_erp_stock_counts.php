<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_counts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_balance_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('snapshot_on_hand');
            $table->unsignedBigInteger('snapshot_movement_id')->nullable();
            $table->unsignedBigInteger('actual')->nullable();
            $table->string('status', 24);
            $table->text('reason')->nullable();
            $table->date('posted_on')->nullable();
            $table->timestamps();
        });
        DB::table('accounts')->insert([
            'code' => 'inventory_adjustment', 'name' => 'Penyesuaian persediaan', 'type' => 'expense',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_counts');
        DB::table('accounts')->where('code', 'inventory_adjustment')->whereNotIn('id', DB::table('journal_lines')->select('account_id'))->delete();
    }
};
