<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('material_issues', fn (Blueprint $table) => $table->foreignId('product_id')->nullable()->constrained()->restrictOnDelete());
        Schema::create('work_materials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('work_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('planned');
            $table->unsignedBigInteger('issued')->default(0);
            $table->unsignedBigInteger('returned')->default(0);
            $table->timestamps();
            $table->unique(['work_order_id', 'product_id']);
        });
        Schema::create('material_returns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('work_material_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('quantity');
            $table->date('returned_on');
            $table->uuid('request_key')->unique();
            $table->timestamps();
        });
        Schema::create('production_cost_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('work_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('expense_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('category', 32);
            $table->unsignedBigInteger('amount');
            $table->date('allocated_on');
            $table->text('reason');
            $table->uuid('request_key')->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_cost_entries');
        Schema::dropIfExists('material_returns');
        Schema::dropIfExists('work_materials');
        Schema::table('material_issues', fn (Blueprint $table) => $table->dropConstrainedForeignId('product_id'));
    }
};
