<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Principals, opportunities with their BOM lines and history (docs/SPEC.md sections 4.2, 7.3, 7.5).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('principals', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('code', 20);
            $table->string('name', 80);
            $table->string('sap_item_group', 30)->nullable();
            $table->text('terms')->nullable();          // T&C printed on quotations
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['company', 'code']);
        });

        Schema::create('opportunities', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('title', 150);
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->foreignId('doctor_id')->nullable()->constrained()->nullOnDelete();
            $table->string('contact_name', 120)->nullable();   // when the contact is not a doctor record
            $table->foreignId('principal_id')->constrained()->restrictOnDelete();
            $table->string('pipeline', 10)->default('standard'); // standard | robotic (C1-C5, phase 6)
            $table->string('channel', 10)->default('direct');    // direct | dealer
            $table->string('stage', 2)->default('A');
            $table->string('stage_before_close', 2)->nullable();
            $table->decimal('expected_value', 15, 2);
            $table->date('expected_close_on');
            $table->string('source', 40);                        // lookup lead_source, carried from the lead
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('loss_reason', 40)->nullable();
            $table->string('competitor', 40)->nullable();
            $table->text('remarks')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company', 'stage']);
            $table->index(['owner_id', 'stage']);
            $table->index(['account_id']);
            $table->index(['source']);
        });

        // BOM lines: what the customer is expected to buy. Changes until the order is final.
        Schema::create('opportunity_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('opportunity_id')->constrained()->cascadeOnDelete();
            $table->string('item_code', 50)->nullable();         // SAP item, once items are read from SAP
            $table->string('product', 40);                       // lookup product_category
            $table->string('description', 200);
            $table->decimal('quantity', 10, 2);
            $table->decimal('unit_value', 15, 2)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('opportunity_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('opportunity_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 15);                          // created | stage | bom | owner
            $table->string('from_stage', 2)->nullable();
            $table->string('to_stage', 2)->nullable();
            $table->json('details')->nullable();
            $table->text('remarks')->nullable();
            $table->foreignId('by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');
            $table->index(['opportunity_id', 'id']);
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->foreignId('opportunity_id')->nullable()->after('closure_reason')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('opportunity_id');
        });
        Schema::dropIfExists('opportunity_history');
        Schema::dropIfExists('opportunity_lines');
        Schema::dropIfExists('opportunities');
        Schema::dropIfExists('principals');
    }
};
