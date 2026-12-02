<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Demos, part 2 (docs/SPEC.md section 11.2): PCPNDT per site, dispatch, return,
 * the engineer's report and the customer feedback form.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('demo_units', function (Blueprint $table) {
            $table->string('home_location', 150)->nullable()->after('location');   // where it goes back to
        });
        DB::table('demo_units')->update(['home_location' => DB::raw('location')]);

        Schema::table('demos', function (Blueprint $table) {
            $table->timestamp('dispatched_at')->nullable();
            $table->foreignId('dispatched_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('at_site_at')->nullable();
            $table->foreignId('returned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('return_condition', 20)->nullable();          // GOOD | NEEDS_SERVICE
            $table->text('engineer_report')->nullable();
            $table->string('feedback_by', 150)->nullable();               // who at the site gave the feedback
            $table->text('feedback_remarks')->nullable();
            $table->decimal('feedback_score', 3, 1)->nullable();
            $table->timestamp('feedback_at')->nullable();
            $table->foreignId('feedback_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
        });

        Schema::create('demo_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('demo_id')->constrained()->cascadeOnDelete();
            $table->string('question_code', 40);
            $table->string('question', 150);                               // the wording asked, kept as it was
            $table->unsignedTinyInteger('score');
            $table->unique(['demo_id', 'question_code']);
        });

        // PCPNDT clearance per site; later demos and deliveries at the site reuse it while valid.
        Schema::create('pcpndt_clearances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->unique()->constrained();
            $table->date('valid_until')->nullable();
            $table->foreignId('cleared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cleared_at')->nullable();
            $table->timestamps();
        });

        // Files are kept, never replaced: a newer upload of the same document is the one that counts.
        Schema::create('pcpndt_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained();
            $table->string('doc_type', 40);
            $table->string('path', 255);
            $table->string('original_name', 200);
            $table->unsignedInteger('size');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');
            $table->index(['account_id', 'doc_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pcpndt_documents');
        Schema::dropIfExists('pcpndt_clearances');
        Schema::dropIfExists('demo_feedback');
        Schema::table('demos', function (Blueprint $table) {
            foreach (['dispatched_by', 'returned_by', 'feedback_user_id'] as $fk) {
                $table->dropConstrainedForeignId($fk);
            }
            $table->dropColumn(['dispatched_at', 'at_site_at', 'return_condition', 'engineer_report', 'feedback_by', 'feedback_remarks', 'feedback_score', 'feedback_at', 'closed_at']);
        });
        Schema::table('demo_units', fn (Blueprint $table) => $table->dropColumn('home_location'));
    }
};
