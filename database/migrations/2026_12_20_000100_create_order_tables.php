<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * From customer PO to sales order (docs/SPEC.md sections 8.2 and 13): the customer
 * creation request Finance decides, and the order request on an opportunity.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->string('gstin', 15)->nullable();        // null: not registered for GST
            $table->char('pan', 10);
            $table->integer('pay_terms_code');              // SAP payment terms group
            $table->string('pay_terms_name', 120);
            $table->string('bill_street', 100);
            $table->string('bill_city', 80);
            $table->char('bill_pin', 6);
            $table->string('bill_state', 3);                // SAP state code
            $table->string('ship_street', 100);
            $table->string('ship_city', 80);
            $table->char('ship_pin', 6);
            $table->string('ship_state', 3);
            $table->string('gst_file', 255)->nullable();    // private disk
            $table->string('gst_file_name', 150)->nullable();
            $table->string('pan_file', 255);
            $table->string('pan_file_name', 150);
            $table->string('status', 12)->default('PENDING'); // PENDING, APPROVED, REJECTED
            $table->string('remarks', 500)->nullable();     // Finance's
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('queue_item_id')->nullable()->constrained('crm_queue')->nullOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['account_id', 'status']);
            $table->index(['status']);
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->char('pan', 10)->nullable()->after('gstin');
        });

        Schema::create('order_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('opportunity_id')->constrained()->restrictOnDelete();
            $table->foreignId('quote_version_id')->constrained()->restrictOnDelete(); // the Proforma Invoice
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->string('po_number', 60);
            $table->date('po_date');
            $table->decimal('po_value', 15, 2);             // before GST, compared with the PI's net
            $table->date('deliver_by');
            $table->string('po_file', 255);
            $table->string('po_file_name', 150);
            $table->string('status', 20);                   // App\Domain\Orders\OrderRules
            $table->json('overdue')->nullable();            // the invoices that put it on hold, as read
            $table->string('remarks', 500)->nullable();     // Finance's on release or rejection
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('queue_item_id')->nullable()->constrained('crm_queue')->nullOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['opportunity_id']);
            $table->index(['account_id', 'status']);
            $table->index(['status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_requests');
        Schema::table('accounts', fn (Blueprint $table) => $table->dropColumn('pan'));
        Schema::dropIfExists('customer_requests');
    }
};
