<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The nightly check of the CRM's postings against SAP (docs/SPEC.md section 6), and what it found.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reconciliation_runs', function (Blueprint $table) {
            $table->id();
            $table->timestamp('ran_at');
            $table->unsignedInteger('checked')->default(0);
            $table->unsignedInteger('differences')->default(0);
            $table->string('summary', 500);
            $table->string('error', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('reconciliation_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reconciliation_run_id')->constrained()->cascadeOnDelete();
            $table->string('code', 15);
            $table->string('doc_type', 30);
            $table->foreignId('queue_item_id')->nullable()->constrained('crm_queue')->nullOnDelete();
            $table->uuid('crm_uuid')->nullable();
            $table->string('sap_key', 30)->nullable();
            $table->decimal('crm_total', 15, 2)->nullable();
            $table->decimal('sap_total', 15, 2)->nullable();
            $table->string('detail', 300)->nullable();
            $table->timestamps();
            $table->index(['reconciliation_run_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliation_issues');
        Schema::dropIfExists('reconciliation_runs');
    }
};
