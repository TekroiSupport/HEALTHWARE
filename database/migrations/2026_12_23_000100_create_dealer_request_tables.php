<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a dealer reports from the portal (docs/SPEC.md section 12): secondary sales, service
 * requests, and which dealer referred a lead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('referred_by_dealer', 15)->nullable()->index()->after('source');
        });

        Schema::create('secondary_sales', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('dealer_card_code', 15)->index();
            $table->string('dealer_name', 100);
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();   // the dealer user
            $table->string('hospital', 150);
            $table->string('city', 80);
            $table->string('item_code', 50);
            $table->string('item_name', 200);
            $table->decimal('quantity', 12, 2);
            $table->decimal('value', 15, 2);                    // sold to the hospital, before GST
            $table->date('sold_on');
            $table->string('serial', 36)->nullable()->index();
            $table->unsignedInteger('sap_card')->nullable()->unique();   // one report per unit
            $table->string('status', 12)->default('SUBMITTED');
            $table->string('remarks', 500)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['company', 'status']);
        });

        Schema::create('service_requests', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('dealer_card_code', 15)->index();
            $table->string('dealer_name', 100);
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();   // the dealer user
            $table->string('hospital', 150);
            $table->string('item_code', 50)->nullable();
            $table->string('item_name', 200);
            $table->string('serial', 36)->nullable();
            $table->unsignedInteger('sap_card')->nullable();
            $table->text('issue');
            $table->string('status', 12)->default('OPEN');
            $table->foreignId('engineer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('respond_by');
            $table->timestamps();
            $table->index(['company', 'status']);
        });

        Schema::create('service_request_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_request_id')->constrained()->cascadeOnDelete();
            $table->string('to_status', 12)->nullable();
            $table->foreignId('engineer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->foreignId('by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_request_events');
        Schema::dropIfExists('service_requests');
        Schema::dropIfExists('secondary_sales');
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn('referred_by_dealer'));
    }
};
