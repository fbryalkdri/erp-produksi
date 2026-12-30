<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Devices that allowed notifications, and the notices sent to each user. A push carries no
     * text: the phone wakes up and asks the server for the newest notices of the signed-in user.
     */
    public function up(): void
    {
        if (! Schema::hasTable('push_subscriptions')) {
            Schema::create('push_subscriptions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('endpoint_hash', 64)->unique();
                $table->text('endpoint');
                $table->string('device', 160)->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('user_notifications')) {
            Schema::create('user_notifications', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('title', 160);
                $table->string('body', 255);
                $table->string('url', 255);
                $table->timestamp('delivered_at')->nullable();
                $table->timestamps();
                $table->index(['user_id', 'delivered_at']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_notifications');
        Schema::dropIfExists('push_subscriptions');
    }
};
