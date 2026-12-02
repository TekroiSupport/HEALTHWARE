<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hospitals and other customer accounts, and their departments (docs/SPEC.md section 8.1).
 * Region comes from the Cluster, so the two can never disagree.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('name', 150);
            $table->string('classification', 40);          // lookup account_classification
            $table->string('tag', 40)->nullable();          // lookup account_tag
            $table->string('address', 250);
            $table->string('area', 80)->nullable();
            $table->string('city', 80);
            $table->string('state', 50)->nullable();
            $table->char('pin', 6)->nullable();
            $table->foreignId('cluster_id')->constrained()->restrictOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('phone', 20)->nullable();
            $table->string('email', 120)->nullable();
            $table->string('website', 150)->nullable();
            $table->string('gstin', 15)->nullable()->index();
            $table->unsignedSmallInteger('beds')->nullable();
            $table->unsignedSmallInteger('ots')->nullable();
            $table->string('sap_card_code', 15)->nullable()->index();
            $table->text('remarks')->nullable();
            $table->string('duplicate_reason', 250)->nullable(); // why it was created despite a possible duplicate
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company', 'cluster_id']);
            $table->index(['owner_id']);
            $table->index(['name']);
            $table->index(['city']);
        });

        Schema::create('account_departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('specialty', 40);                // lookup specialty
            $table->unsignedSmallInteger('beds')->nullable();
            $table->unsignedSmallInteger('ots')->nullable();
            $table->string('cases', 250)->nullable();       // e.g. "~120 PCNL / URS per month"
            $table->string('equipment', 250)->nullable();   // equipment list as given
            $table->timestamps();
            $table->unique(['account_id', 'specialty']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_departments');
        Schema::dropIfExists('accounts');
    }
};
