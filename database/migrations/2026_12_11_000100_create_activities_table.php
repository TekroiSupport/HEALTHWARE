<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Activities (docs/SPEC.md section 14), and the marks that stop an escalation
 * being sent twice (section 9.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activities', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('type', 40);                         // lookup activity_type
            $table->string('subject', 150);
            $table->dateTime('starts_at');
            $table->unsignedSmallInteger('duration_minutes')->nullable();
            $table->string('status', 12)->default('PLANNED');
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('opportunity_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('doctor_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->string('outcome', 40)->nullable();          // lookup call_outcome
            $table->string('next_action', 40)->nullable();      // lookup next_action
            $table->date('follow_up_on')->nullable();
            $table->foreignId('follow_up_activity_id')->nullable()->constrained('activities')->nullOnDelete();
            $table->foreignId('rescheduled_to_id')->nullable()->constrained('activities')->nullOnDelete();
            $table->text('remarks')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['owner_id', 'status', 'starts_at']);
            $table->index(['status', 'starts_at']);
            $table->index(['account_id', 'starts_at']);
            $table->index(['lead_id']);
            $table->index(['opportunity_id', 'starts_at']);
            $table->index(['doctor_id', 'starts_at']);
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->timestamp('escalated_at')->nullable();
        });
        Schema::table('quote_versions', function (Blueprint $table) {
            $table->timestamp('escalated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('quote_versions', fn (Blueprint $t) => $t->dropColumn('escalated_at'));
        Schema::table('leads', fn (Blueprint $t) => $t->dropColumn('escalated_at'));
        Schema::dropIfExists('activities');
    }
};
