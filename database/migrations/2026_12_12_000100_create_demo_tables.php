<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Demo units and demo bookings (docs/SPEC.md sections 4.2 and 11).
 */
return new class extends Migration
{
    public function up(): void
    {
        // The demo unit master, owned by the CRM: one row per serial number.
        Schema::create('demo_units', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('serial', 40);
            $table->string('item_code', 50)->nullable();          // the SAP item
            $table->string('model', 150);
            $table->foreignId('principal_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_ultrasound')->default(false);
            $table->foreignId('region_id')->nullable()->constrained()->nullOnDelete();   // home region
            $table->string('warehouse_code', 20)->nullable();      // SAP demo warehouse
            $table->string('location', 150);                       // where it is now
            $table->string('condition', 20)->default('GOOD');      // GOOD | NEEDS_SERVICE
            $table->decimal('cost_per_demo', 14, 2)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['company', 'serial']);
        });

        Schema::create('demos', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('demo_no', 20)->nullable();
            $table->foreignId('opportunity_id')->constrained();
            $table->foreignId('account_id')->constrained();
            $table->foreignId('unit_id')->constrained('demo_units');
            $table->foreignId('requested_by')->constrained('users');
            $table->foreignId('cae_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->date('booked_ends_on');                         // the end first asked for, before extensions
            $table->date('extension_to')->nullable();               // an extension waiting for approval
            $table->text('extension_reason')->nullable();
            $table->string('site', 250);
            $table->text('reason');
            $table->string('status', 20);
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->date('returned_on')->nullable();
            $table->timestamp('waiting_since')->nullable();         // a request or extension waiting for the approver
            $table->timestamp('escalated_at')->nullable();
            $table->timestamps();
            $table->index(['unit_id', 'status']);
            $table->index(['status', 'waiting_since']);
            $table->index('opportunity_id');
        });

        // The bill of material that goes with the unit.
        Schema::create('demo_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('demo_id')->constrained()->cascadeOnDelete();
            $table->string('item_code', 50);
            $table->string('description', 200);
            $table->decimal('quantity', 10, 2);
        });

        // Every step, never edited.
        Schema::create('demo_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('demo_id')->constrained()->cascadeOnDelete();
            $table->string('action', 20);
            $table->string('to_status', 20);
            $table->text('remarks')->nullable();
            $table->foreignId('by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');
            $table->index(['demo_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demo_events');
        Schema::dropIfExists('demo_lines');
        Schema::dropIfExists('demos');
        Schema::dropIfExists('demo_units');
    }
};
