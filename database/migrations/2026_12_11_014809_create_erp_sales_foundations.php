<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['customers', 'vendors'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->id();
                $table->string('name')->index();
                $table->string('contact')->nullable();
                $table->string('phone', 40)->nullable()->index();
                $table->string('email')->nullable()->index();
                $table->text('address')->nullable();
                $table->boolean('active')->default(true);
                $table->boolean('reminder_opt_out')->default(false);
                $table->timestamps();
            });
        }
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->string('sku', 60)->unique();
            $table->string('name');
            $table->string('type', 20);
            $table->string('cup_type')->nullable();
            $table->string('size')->nullable();
            $table->unsignedBigInteger('sale_price');
            $table->unsignedBigInteger('minimum_stock')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        Schema::create('product_unit_conversions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('unit', 24);
            $table->unsignedInteger('pcs_per_unit');
            $table->unique(['product_id', 'unit']);
        });
        Schema::create('leads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('contact')->nullable();
            $table->string('phone', 40)->nullable()->index();
            $table->string('email')->nullable()->index();
            $table->string('source')->nullable();
            $table->string('status', 24)->index();
            $table->unsignedBigInteger('estimated_value')->default(0);
            $table->text('notes')->nullable();
            $table->text('lost_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('lead_activities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lead_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->text('description');
            $table->date('follow_up_on')->nullable()->index();
            $table->timestamp('done_at')->nullable();
            $table->timestamps();
        });
        Schema::create('quotations', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('lead_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('revises_id')->nullable()->constrained('quotations')->restrictOnDelete();
            $table->string('status', 16);
            $table->unsignedInteger('version')->default(1);
            $table->date('issue_date')->index();
            $table->date('valid_until');
            $table->unsignedBigInteger('total');
            $table->string('terms')->nullable();
            $table->text('notes')->nullable();
            $table->text('acceptance')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('sales_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('quotation_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('pic_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 24);
            $table->unsignedInteger('version')->default(1);
            $table->date('order_date')->index();
            $table->date('requested_on')->nullable();
            $table->date('target_on')->nullable();
            $table->text('address');
            $table->text('notes')->nullable();
            $table->string('terms')->nullable();
            $table->unsignedBigInteger('total');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'order_date']);
        });
        foreach (['quotations' => 'quotation', 'sales_orders' => 'sales_order'] as $document => $key) {
            Schema::create($key.'_items', function (Blueprint $table) use ($document, $key): void {
                $table->id();
                $table->foreignId($key.'_id')->constrained($document)->restrictOnDelete();
                $table->foreignId('product_id')->constrained()->restrictOnDelete();
                $table->string('sku', 60);
                $table->string('name');
                $table->text('description')->nullable();
                $table->string('unit', 24);
                $table->unsignedInteger('units');
                $table->unsignedInteger('pcs_per_unit');
                $table->unsignedBigInteger('quantity');
                $table->unsignedBigInteger('unit_price');
                $table->unsignedBigInteger('discount');
                $table->unsignedBigInteger('total');
            });
        }
    }

    public function down(): void
    {
        foreach (['sales_order_items', 'quotation_items', 'sales_orders', 'quotations', 'lead_activities', 'leads', 'product_unit_conversions', 'products', 'vendors', 'customers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
