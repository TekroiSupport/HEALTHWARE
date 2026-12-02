<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Leads, their history of status changes and assignments (docs/SPEC.md sections 7.1 and 7.2),
 * and in-app notifications.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('contact_name', 120);
            $table->string('mobile', 15)->nullable();            // +91XXXXXXXXXX
            $table->string('email', 120)->nullable();
            $table->string('specialty', 40)->nullable();          // lookup specialty, for clinicians
            $table->string('contact_role', 40)->nullable();       // lookup contact_role, for others
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete(); // existing hospital
            $table->string('hospital_name', 150)->nullable();     // when not an account yet
            $table->string('city', 80);
            $table->char('pin', 6)->nullable();
            $table->foreignId('cluster_id')->constrained()->restrictOnDelete();
            $table->string('product_interest', 40);               // lookup product_category
            $table->string('source', 40);                         // lookup lead_source
            $table->text('requirement')->nullable();              // current requirement, if any
            $table->string('status', 15)->default('NEW');
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->date('follow_up_on')->nullable();
            $table->string('cold_call_reason', 40)->nullable();
            $table->string('closure_reason', 40)->nullable();
            $table->text('remarks')->nullable();
            $table->string('duplicate_reason', 250)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company', 'status']);
            $table->index(['cluster_id', 'status']);
            $table->index(['owner_id', 'status']);
            $table->index(['mobile']);
            $table->index(['source']);
        });

        // Every status change and assignment, never edited (reports and audit read it).
        Schema::create('lead_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 15);                           // created | assigned | status
            $table->string('from_status', 15)->nullable();
            $table->string('to_status', 15)->nullable();
            $table->foreignId('from_owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('to_owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('details')->nullable();                  // reason codes, communication type, follow-up date
            $table->text('remarks')->nullable();
            $table->foreignId('by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');
            $table->index(['lead_id', 'id']);
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('lead_history');
        Schema::dropIfExists('leads');
    }
};
