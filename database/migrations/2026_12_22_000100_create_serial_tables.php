<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Serials allocated to end users and installation reports (docs/SPEC.md section 12).
 * A unit is the SAP equipment card SAP created on delivery, kept by its number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('serial_allocations', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('sap_card')->unique();          // OINS.insID
            $table->string('serial', 36);
            $table->string('item_code', 50);
            $table->foreignId('dealer_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('end_user_po_line_id')->constrained()->restrictOnDelete();
            $table->foreignId('allocated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['dealer_order_id', 'end_user_po_line_id']);
            $table->index('serial');
        });

        Schema::create('installations', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('sap_card')->unique();          // one installation per unit
            $table->string('serial', 36)->index();
            $table->string('item_code', 50);
            $table->foreignId('dealer_order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('order_request_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('installed_on');
            $table->string('location', 254);
            $table->string('report_file', 255);
            $table->string('report_file_name', 150);
            $table->foreignId('queue_item_id')->nullable()->constrained('crm_queue')->nullOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('installations');
        Schema::dropIfExists('serial_allocations');
    }
};
