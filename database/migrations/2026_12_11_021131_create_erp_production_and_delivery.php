<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->foreignId('credit_approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('credit_reason')->nullable();
        });
        Schema::table('sales_order_items', function (Blueprint $table): void {
            $table->unsignedBigInteger('net_delivered')->default(0);
            $table->unsignedBigInteger('in_transit')->default(0);
        });
        Schema::create('work_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('sales_order_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_to')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('target_quantity');
            $table->unsignedBigInteger('issued')->default(0);
            $table->unsignedBigInteger('good')->default(0);
            $table->unsignedBigInteger('rejected')->default(0);
            $table->unsignedBigInteger('abnormal_rejected')->default(0);
            $table->date('target_on')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('status', 24)->index();
            $table->text('notes')->nullable();
            $table->text('qc_notes')->nullable();
            $table->timestamps();
        });
        Schema::create('design_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('work_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('file_path');
            $table->string('status', 20);
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_evidence')->nullable();
            $table->timestamps();
            $table->unique(['work_order_id', 'version']);
        });
        Schema::create('material_issues', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('work_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('quantity');
            $table->uuid('request_key')->unique();
            $table->date('issue_date');
            $table->timestamps();
        });
        Schema::create('deliveries', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('sales_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->text('address');
            $table->string('courier');
            $table->string('status', 24)->index();
            $table->date('dispatch_on');
            $table->date('delivered_on')->nullable();
            $table->string('receiver')->nullable();
            $table->string('proof_path')->nullable();
            $table->text('failure_reason')->nullable();
            $table->unsignedBigInteger('delivery_cost')->default(0);
            $table->uuid('request_key')->unique();
            $table->timestamps();
        });
        Schema::create('delivery_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_order_item_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('quantity');
            $table->unsignedBigInteger('delivered_cost')->default(0);
            $table->unsignedBigInteger('returned')->default(0);
            $table->unique(['delivery_id', 'sales_order_item_id']);
        });
        Schema::create('delivery_returns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('quantity');
            $table->date('returned_on');
            $table->boolean('usable');
            $table->text('reason');
            $table->uuid('request_key')->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['delivery_returns', 'delivery_items', 'deliveries', 'material_issues', 'design_versions', 'work_orders'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('sales_order_items', fn (Blueprint $table) => $table->dropColumn(['net_delivered', 'in_transit']));
        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('credit_approved_by');
            $table->dropColumn('credit_reason');
        });
    }
};
