<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenders (docs/SPEC.md section 23.4): the tender with its key dates, go / no-go, EMD and result;
 * the compliance matrix; the log of pre-bid queries, representations and corrigenda; and the
 * other bidders' prices at the financial opening.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenders', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('portal', 20);                                   // lookup tender_portal
            $table->string('reference', 100);                               // e.g. GEM/2026/B/5412345
            $table->string('title', 200);
            $table->foreignId('account_id')->constrained()->restrictOnDelete(); // the buyer
            $table->string('item', 200);
            $table->unsignedInteger('quantity');
            $table->decimal('estimated_value', 15, 2);
            $table->foreignId('principal_id')->nullable()->constrained()->nullOnDelete();
            $table->string('product', 40)->nullable();                      // lookup product_category
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('opportunity_id')->nullable()->constrained()->nullOnDelete();
            $table->string('stage', 12)->default('CAPTURED');               // TenderRules
            foreach (['published_on', 'pre_bid_on', 'query_close_on', 'bid_due_on', 'technical_opening_on', 'financial_opening_on'] as $d) {
                $table->date($d)->nullable();
            }
            // go / no-go
            $table->string('recommendation', 6)->nullable();                // GO | NO_GO
            $table->text('recommendation_reason')->nullable();
            $table->json('checklist')->nullable();                          // the Exec's answers
            $table->foreignId('recommended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recommended_at')->nullable();
            $table->string('approver_role', 6)->nullable();                 // RM | NSM
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_remarks', 500)->nullable();
            // EMD
            $table->decimal('emd_amount', 15, 2)->nullable();
            $table->string('emd_instrument', 10)->nullable();               // BG | DD | ONLINE | FDR
            $table->string('emd_reference', 100)->nullable();
            $table->date('emd_valid_until')->nullable();
            $table->string('emd_status', 12)->default('NOT_ISSUED');        // NOT_ISSUED | SUBMITTED | REFUNDED | FORFEITED | EXEMPT
            $table->date('emd_status_on')->nullable();
            // result
            $table->decimal('our_price', 15, 2)->nullable();
            $table->unsignedTinyInteger('our_rank')->nullable();
            $table->string('closed_reason', 500)->nullable();
            $table->date('closed_on')->nullable();                          // won, lost, no-go or cancelled
            $table->json('reminders_sent')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company', 'portal', 'reference']);
            $table->index(['stage', 'bid_due_on']);
            $table->index(['owner_id', 'stage']);
        });

        Schema::create('tender_clauses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tender_id')->constrained()->cascadeOnDelete();
            $table->string('clause_no', 20);
            $table->text('requirement');
            $table->text('response')->nullable();
            $table->foreignId('source_library_item_id')->nullable()->constrained('library_items')->nullOnDelete();
            $table->string('source_note', 150)->nullable();
            $table->string('status', 12)->default('PENDING');
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('tender_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tender_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);                                     // PRE_BID_QUERY | REPRESENTATION | CORRIGENDUM
            $table->date('logged_on');
            $table->string('clause_no', 20)->nullable();
            $table->string('raised_by', 100);
            $table->text('summary');
            $table->string('status', 10)->default('OPEN');                  // OPEN | ANSWERED | CLOSED
            $table->date('response_due_on')->nullable();
            $table->text('response')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('tender_bids', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tender_id')->constrained()->cascadeOnDelete();
            $table->string('bidder', 100);
            $table->decimal('price', 15, 2);
            $table->unsignedTinyInteger('rank');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tender_bids');
        Schema::dropIfExists('tender_log');
        Schema::dropIfExists('tender_clauses');
        Schema::dropIfExists('tenders');
    }
};
