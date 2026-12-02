<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Item copy from SAP, principal discount bands, quotation versions and lines
 * (docs/SPEC.md sections 2.1, 4.3, 9).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Copy of SAP items (OITM, ITM1, U_MSP). Filled by the SAP sync once connected;
        // until then by crm:import-items. Cost is read by the NSM's screens only.
        Schema::create('sap_items', function (Blueprint $table) {
            $table->string('item_code', 50)->primary();
            $table->string('company', 10)->default('HWPL');
            $table->string('name', 200);
            $table->string('part_number', 50)->nullable();
            $table->string('principal_code', 20)->nullable()->index();
            $table->string('product', 40)->nullable();      // lookup product_category
            $table->decimal('mrp', 15, 2);
            $table->decimal('msp', 15, 2)->nullable();
            $table->decimal('cost', 15, 2)->nullable();
            $table->boolean('is_ultrasound')->default(false);
            $table->boolean('active')->default(true);
            $table->string('source', 10)->default('import');  // import | sap
            $table->timestamps();
            $table->index(['company', 'active', 'principal_code']);
        });

        Schema::create('principal_discount_bands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('principal_id')->constrained()->cascadeOnDelete();
            $table->decimal('up_to_percent', 5, 2)->nullable(); // null = no upper limit
            $table->string('approver_role', 10)->nullable();    // null = the Sales Exec applies it
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('quote_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('opportunity_id')->constrained()->cascadeOnDelete();
            $table->string('quote_no', 20);
            $table->unsignedSmallInteger('version');
            $table->string('category', 2);                     // BQ | DQ | PI
            $table->unsignedSmallInteger('dq_sequence')->nullable();
            $table->string('status', 15)->default('DRAFT');
            $table->json('route')->nullable();                 // approval steps from ApprovalRoute
            $table->string('route_summary', 80)->nullable();
            $table->string('blocked_reason', 250)->nullable();
            $table->decimal('total_mrp', 15, 2)->default(0);
            $table->decimal('total_net', 15, 2)->default(0);
            $table->unsignedSmallInteger('lines_below_msp')->default(0);
            $table->date('valid_until')->nullable();
            $table->text('remarks')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['opportunity_id', 'version']);
            $table->index(['status']);
        });

        Schema::create('quote_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quote_version_id')->constrained()->cascadeOnDelete();
            $table->string('item_code', 50);
            $table->string('name', 200);
            $table->string('part_number', 50)->nullable();
            $table->decimal('quantity', 10, 2);
            $table->decimal('mrp', 15, 2);                     // frozen from the item copy
            $table->decimal('msp', 15, 2)->nullable();         // frozen; never printed
            $table->decimal('cost', 15, 2)->nullable();        // frozen; NSM only
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->decimal('net_unit', 15, 2);
            $table->decimal('net_total', 15, 2);
            $table->decimal('below_msp_percent', 5, 2)->default(0);
            $table->string('msp_reason', 250)->nullable();     // why below MSP
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quote_lines');
        Schema::dropIfExists('quote_versions');
        Schema::dropIfExists('principal_discount_bands');
        Schema::dropIfExists('sap_items');
    }
};
