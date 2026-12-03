<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Clinical Apps desk (docs/SPEC.md section 23.7): each engineer's skills by principal,
 * training given at customer sites, and the cases each installed unit (a SAP equipment card)
 * does a month against what the site expected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cae_skills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('principal_id')->constrained()->cascadeOnDelete();
            $table->string('level', 10);                         // ClinicalRules::LEVELS
            $table->string('note', 120)->nullable();             // e.g. "console", "bedside"
            $table->timestamps();

            $table->unique(['user_id', 'principal_id']);
        });

        Schema::create('cae_trainings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();      // the engineer
            $table->foreignId('account_id')->constrained()->restrictOnDelete();  // the customer site
            $table->foreignId('principal_id')->nullable()->constrained()->nullOnDelete();
            $table->string('topic', 150);
            $table->date('trained_on');
            $table->string('status', 10)->default('SCHEDULED');  // SCHEDULED | COMPLETED
            $table->unsignedSmallInteger('trainees')->nullable();
            $table->boolean('certificates')->default(false);
            $table->string('remarks', 500)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'trained_on']);
        });

        // keyed by the SAP equipment card (OINS.insID): a unit SAP knows, installed or not in the CRM
        Schema::create('equipment_expectations', function (Blueprint $table) {
            $table->unsignedInteger('sap_card')->primary();
            $table->unsignedSmallInteger('expected_cases_per_month');
            $table->foreignId('set_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('equipment_usage', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('sap_card');
            $table->char('month', 7);                             // Y-m
            $table->unsignedSmallInteger('cases');
            $table->foreignId('logged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['sap_card', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_usage');
        Schema::dropIfExists('equipment_expectations');
        Schema::dropIfExists('cae_trainings');
        Schema::dropIfExists('cae_skills');
    }
};
