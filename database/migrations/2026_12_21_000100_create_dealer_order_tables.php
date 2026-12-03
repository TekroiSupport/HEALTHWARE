<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dealer orders, end-user POs and the links between their lines (docs/SPEC.md section 12).
 * The dealer is a SAP customer of HWPL's Dealer group, kept by its SAP code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dealer_orders', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('dealer_card_code', 15)->index();
            $table->string('dealer_name', 100);
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();   // who raised it
            $table->foreignId('opportunity_id')->nullable()->constrained()->nullOnDelete();
            $table->string('po_number', 60);
            $table->date('po_date');
            $table->date('deliver_by');
            $table->string('po_file', 255);
            $table->string('po_file_name', 150);
            $table->decimal('total', 15, 2)->default(0);       // dealer price × quantity, before GST
            $table->string('status', 20);                      // App\Domain\Dealers\DealerOrderRules
            $table->string('approver_role', 10);               // RM | NSM
            $table->json('overdue')->nullable();
            $table->string('remarks', 500)->nullable();
            $table->string('end_user_pos', 100)->nullable();   // end-user PO numbers sent with the sales order
            $table->foreignId('queue_item_id')->nullable()->constrained('crm_queue')->nullOnDelete();
            $table->timestamps();
            $table->index(['company', 'status']);
            $table->index(['owner_id']);
        });

        Schema::create('dealer_order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dealer_order_id')->constrained()->cascadeOnDelete();
            $table->string('item_code', 50);
            $table->string('name', 200);
            $table->string('part_number', 50)->nullable();
            $table->decimal('quantity', 12, 2);
            $table->decimal('mrp', 15, 2);
            $table->decimal('msp', 15, 2)->nullable();
            $table->decimal('unit_price', 15, 2);              // dealer selling price
            $table->decimal('end_user_price', 15, 2)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
            $table->index(['item_code']);
        });

        Schema::create('dealer_order_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dealer_order_id')->constrained()->cascadeOnDelete();
            $table->string('action', 15);                      // submitted | approved | returned | rejected | resubmitted | released | queued
            $table->string('remarks', 500)->nullable();
            $table->foreignId('by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('end_user_pos', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('dealer_card_code', 15)->index();
            $table->string('dealer_name', 100);
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('end_user', 120);                   // person, e.g. the doctor
            $table->string('organisation', 150);
            $table->string('address', 250)->nullable();
            $table->foreignId('opportunity_id')->nullable()->constrained()->nullOnDelete();
            $table->string('po_number', 60);
            $table->date('po_date');
            $table->string('po_file', 255);
            $table->string('po_file_name', 150);
            $table->decimal('total', 15, 2)->default(0);
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['opportunity_id']);
            $table->index(['owner_id']);
        });

        Schema::create('end_user_po_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('end_user_po_id')->constrained()->cascadeOnDelete();
            $table->string('item_code', 50);
            $table->string('name', 200);
            $table->decimal('quantity', 12, 2);
            $table->decimal('unit_price', 15, 2);              // end-user price
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('dealer_order_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dealer_order_line_id')->constrained()->restrictOnDelete();
            $table->foreignId('end_user_po_line_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 12, 2);
            $table->foreignId('linked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['dealer_order_line_id', 'end_user_po_line_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dealer_order_links');
        Schema::dropIfExists('end_user_po_lines');
        Schema::dropIfExists('end_user_pos');
        Schema::dropIfExists('dealer_order_events');
        Schema::dropIfExists('dealer_order_lines');
        Schema::dropIfExists('dealer_orders');
    }
};
