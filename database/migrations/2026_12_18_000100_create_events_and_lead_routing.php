<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marketing events and lead routing (docs/SPEC.md section 7.2): events, leads and
 * opportunities tagged to them, bulk uploads, the Sales Ops queue (a lead whose PIN or
 * city maps to no cluster) and transfers of a lead to another region.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('name', 150);
            $table->string('type', 40);                          // lookup event_type
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('city', 80);
            $table->string('venue', 150)->nullable();
            $table->string('organiser', 150)->nullable();
            $table->json('products')->nullable();                // lookup product_category codes featured
            $table->decimal('cost', 14, 2)->nullable();
            $table->text('remarks')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['company', 'starts_on']);
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->foreignId('event_id')->nullable()->after('source')->constrained()->nullOnDelete();
        });
        // a bulk-uploaded lead whose PIN or city is in no cluster waits for Sales Ops.
        // SQL Server will not change a column a foreign key depends on: drop it, change, add it back.
        Schema::table('leads', fn (Blueprint $table) => $table->dropForeign(['cluster_id']));
        Schema::table('leads', fn (Blueprint $table) => $table->unsignedBigInteger('cluster_id')->nullable()->change());
        Schema::table('leads', fn (Blueprint $table) => $table->foreign('cluster_id')->references('id')->on('clusters')->restrictOnDelete());

        Schema::table('opportunities', function (Blueprint $table) {
            $table->foreignId('event_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::create('lead_uploads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->string('file_name', 200);
            $table->unsignedInteger('rows');
            $table->unsignedInteger('saved');
            $table->unsignedInteger('unrouted');                 // saved without a cluster: Sales Ops queue
            $table->unsignedInteger('rejected');
            $table->json('rejections')->nullable();              // [{line, name, reasons}]
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');
        });

        // a lead going to another region: the sending RM asks, the receiving RM approves
        Schema::create('lead_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('to_region_id')->constrained('regions');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 250);
            $table->string('status', 10)->default('PENDING');    // PENDING | APPROVED | REJECTED
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_remarks', 250)->nullable();
            $table->timestamps();
            $table->index(['to_region_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_transfers');
        Schema::dropIfExists('lead_uploads');
        Schema::table('opportunities', fn (Blueprint $table) => $table->dropConstrainedForeignId('event_id'));
        Schema::table('leads', fn (Blueprint $table) => $table->dropConstrainedForeignId('event_id'));
    }
};
