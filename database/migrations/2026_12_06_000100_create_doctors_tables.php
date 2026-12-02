<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doctors, kept apart from accounts so one doctor can work at many hospitals,
 * and their consent to be contacted per channel (docs/SPEC.md section 8.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doctors', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('name', 120);
            $table->string('specialty', 40);                 // lookup specialty
            $table->string('focus', 120)->nullable();         // e.g. "Endourology & stone disease"
            $table->string('kol_level', 20)->nullable();      // lookup kol_level
            $table->string('mobile', 15)->nullable();         // +91XXXXXXXXXX
            $table->string('email', 120)->nullable();
            $table->text('remarks')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Unique per company, checked by the app: SQL Server's unique index would allow only one empty mobile.
            $table->index(['company', 'mobile']);
            $table->index(['name']);
        });

        Schema::create('account_doctor', function (Blueprint $table) {
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('doctor_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_primary')->default(false);
            $table->string('designation', 80)->nullable();    // e.g. "HOD Urology", "Visiting consultant"
            $table->timestamps();
            $table->primary(['account_id', 'doctor_id']);
            $table->index(['doctor_id', 'is_primary']);
        });

        // Never updated or deleted: each grant or withdrawal is a new row.
        Schema::create('doctor_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doctor_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 10);                    // whatsapp | email
            $table->boolean('granted');
            $table->string('source', 40);                     // lookup consent_source
            $table->string('remarks', 250)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recorded_at');
            $table->index(['doctor_id', 'channel', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_consents');
        Schema::dropIfExists('account_doctor');
        Schema::dropIfExists('doctors');
    }
};
