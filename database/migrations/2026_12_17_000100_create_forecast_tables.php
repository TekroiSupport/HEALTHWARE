<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Forecast for principal POs (docs/SPEC.md section 10): a status per item of an
 * opportunity's forecast document, its history, and the monthly locked snapshot.
 */
return new class extends Migration
{
    public function up(): void
    {
        // per opportunity and item, so it carries over when a newer version is issued
        Schema::create('forecast_statuses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('opportunity_id')->constrained()->cascadeOnDelete();
            $table->string('item_code', 50);
            $table->string('status', 20);
            $table->boolean('overridden')->default(false);        // last set by the RM or NSM, not the owner
            $table->foreignId('set_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('set_at');
            $table->unique(['opportunity_id', 'item_code']);
        });

        // every change, never edited
        Schema::create('forecast_status_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('opportunity_id')->constrained()->cascadeOnDelete();
            $table->string('item_code', 50);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->boolean('override')->default(false);
            $table->string('reason', 250)->nullable();
            $table->foreignId('by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');
            $table->index(['opportunity_id', 'id']);
        });

        // taken on the 1st of each month, never changed: forecast vs actual
        Schema::create('forecast_snapshots', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->char('taken_for', 7);                         // Y-m: the month that began
            $table->timestamp('taken_at');
            $table->char('forecast_month', 7);                    // Y-m the line was forecast for
            $table->foreignId('opportunity_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->unsignedBigInteger('account_id')->nullable();
            $table->unsignedBigInteger('principal_id')->nullable();
            $table->string('document', 40);                       // "QT-1001 v2 · PI"
            $table->string('item_code', 50);
            $table->string('item_name', 200);
            $table->decimal('quantity', 10, 2);
            $table->decimal('value', 15, 2);
            $table->string('status', 20)->nullable();
            $table->index(['company', 'taken_for']);
            $table->index(['taken_for', 'forecast_month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forecast_snapshots');
        Schema::dropIfExists('forecast_status_events');
        Schema::dropIfExists('forecast_statuses');
    }
};
