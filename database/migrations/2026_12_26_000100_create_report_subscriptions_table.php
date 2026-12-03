<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reports pushed to a person daily, weekly or monthly (docs/SPEC.md section 16).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('code', 3);                         // R01..R27
            $table->json('filters')->nullable();             // region, cluster, principal, owner (the period follows the frequency)
            $table->string('frequency', 8);                  // daily | weekly | monthly
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'code', 'frequency']);
        });

        Schema::create('report_pushes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_subscription_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('file', 255);                     // private disk
            $table->string('file_name', 150);
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_pushes');
        Schema::dropIfExists('report_subscriptions');
    }
};
