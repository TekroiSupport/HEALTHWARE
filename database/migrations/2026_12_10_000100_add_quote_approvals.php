<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Approval of quotation versions and issuing them (docs/SPEC.md sections 9.3 to 9.5).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quote_versions', function (Blueprint $table) {
            $table->string('pending_role', 10)->nullable()->after('status');  // RM | SUPPORT | NSM while PENDING
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->index(['status', 'pending_role']);
        });

        // Every decision, never edited. Approvals are bound to the version they were given on.
        Schema::create('quote_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quote_version_id')->constrained()->cascadeOnDelete();
            $table->string('step_role', 10);                 // RM | SUPPORT | NSM, or EXEC for a submission
            $table->string('action', 12);                    // submitted | approve | reject | send_back | forward | issued
            $table->text('remarks')->nullable();
            $table->foreignId('by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');
            $table->index(['quote_version_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quote_approvals');
        Schema::table('quote_versions', function (Blueprint $table) {
            $table->dropIndex(['status', 'pending_role']);
            $table->dropConstrainedForeignId('issued_by');
            $table->dropColumn(['pending_role', 'submitted_at', 'approved_at', 'issued_at']);
        });
    }
};
