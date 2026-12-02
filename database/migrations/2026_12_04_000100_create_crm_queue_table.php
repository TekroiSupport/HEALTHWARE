<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every write to SAP goes through this queue (docs/SPEC.md section 6).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_queue', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();                 // sent to SAP as U_CRMUUID
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('doc_type', 30);                  // App\Sap\DocumentType
            $table->string('operation', 10);                 // create | update
            $table->string('record_type', 40);               // e.g. quotation_version
            $table->unsignedBigInteger('record_id');
            $table->unsignedInteger('record_version')->default(1);
            $table->json('payload');
            $table->foreignId('depends_on')->nullable()->constrained('crm_queue')->nullOnDelete();
            $table->string('status', 10)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->string('sap_key', 30)->nullable();       // DocEntry, or CardCode for a business partner
            $table->unsignedInteger('sap_docnum')->nullable();
            $table->text('error')->nullable();               // SAP's message, verbatim
            $table->timestamps();
            $table->timestamp('posted_at')->nullable();

            // a double click or a retried request never queues the same change twice
            $table->unique(['record_type', 'record_id', 'record_version', 'doc_type', 'operation'], 'crm_queue_once');
            $table->index(['status', 'next_attempt_at']);
            $table->index(['record_type', 'record_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_queue');
    }
};
