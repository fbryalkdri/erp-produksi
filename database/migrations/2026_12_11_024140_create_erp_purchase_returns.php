<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goods_receipt_items', fn (Blueprint $table) => $table->unsignedBigInteger('returned_good')->default(0));
        Schema::create('purchase_returns', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('goods_receipt_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('quantity');
            $table->date('returned_on');
            $table->text('reason');
            $table->uuid('request_key')->unique();
            $table->timestamps();
        });
        DB::table('accounts')->insert([
            'code' => 'vendor_credit', 'name' => 'Kredit vendor belum dialokasikan', 'type' => 'asset',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_returns');
        Schema::table('goods_receipt_items', fn (Blueprint $table) => $table->dropColumn('returned_good'));
        DB::table('accounts')->where('code', 'vendor_credit')->whereNotIn('id', DB::table('journal_lines')->select('account_id'))->delete();
    }
};
