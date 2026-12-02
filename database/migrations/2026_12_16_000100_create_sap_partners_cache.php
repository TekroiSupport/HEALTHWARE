<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SAP customers and leads (OCRD types C and L), cached for "search before create" and
 * linking accounts (docs/SPEC.md sections 2.1, 8.1); who linked an account to SAP.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sap_bps', function (Blueprint $table) {
            $table->string('card_code', 15)->primary();
            $table->string('company', 10)->default('HWPL');
            $table->string('name', 100);
            $table->char('card_type', 1);                      // C | L
            $table->string('gstin', 20)->nullable()->index();  // bill-to GSTIN, or UN_REGSTD_PARTY
            $table->string('phone1', 20)->nullable();
            $table->string('phone2', 20)->nullable();
            $table->string('cellular', 50)->nullable();
            $table->string('email', 100)->nullable();
            $table->string('city', 100)->nullable()->index();
            $table->string('state', 3)->nullable();
            $table->string('zip', 20)->nullable();
            $table->integer('slp_code')->nullable();
            $table->integer('group_code')->nullable();
            $table->boolean('frozen')->default(false);
            $table->date('sap_updated_on')->nullable();
            $table->timestamps();
            $table->index('name');
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->foreignId('sap_linked_by')->nullable()->after('sap_card_code')->constrained('users')->nullOnDelete();
            $table->timestamp('sap_linked_at')->nullable()->after('sap_linked_by');
        });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sap_linked_by');
            $table->dropColumn('sap_linked_at');
        });
        Schema::dropIfExists('sap_bps');
    }
};
