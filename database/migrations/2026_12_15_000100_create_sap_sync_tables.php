<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The SAP cache (docs/SPEC.md section 2.1): items and sales employees, and how a principal
 * is found in SAP (its manufacturer and price-list prefix, checked in HWPL's SAP).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('principals', function (Blueprint $table) {
            $table->unsignedInteger('sap_firm_code')->nullable()->after('sap_item_group');   // OMRC manufacturer
            $table->string('sap_price_prefix', 20)->nullable()->after('sap_firm_code');       // "BK" in "BK Equipment MSP"
        });
        foreach (['BK' => [3, 'BK'], 'DORNIER' => [5, 'DAMS'], 'RW' => [15, 'RW'], 'EMS' => [2, 'EMS'], 'WELLEAD' => [28, 'WELLEAD'], 'MICROPORT' => [33, 'MICROPORT']] as $code => [$firm, $prefix]) {
            DB::table('principals')->where('code', $code)->whereNull('sap_firm_code')->update(['sap_firm_code' => $firm, 'sap_price_prefix' => $prefix]);
        }

        Schema::table('sap_items', function (Blueprint $table) {
            $table->string('sap_item_group', 60)->nullable()->after('product');
            $table->boolean('serial_managed')->default(false)->after('is_ultrasound');
            $table->date('sap_updated_on')->nullable();
        });

        Schema::create('sap_sales_employees', function (Blueprint $table) {
            $table->unsignedInteger('slp_code')->primary();
            $table->string('name', 155);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        // where each sync got to
        Schema::create('sap_sync_state', function (Blueprint $table) {
            $table->string('name', 40)->primary();
            $table->string('value', 100)->nullable();
            $table->timestamp('ran_at')->nullable();
            $table->text('last_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sap_sync_state');
        Schema::dropIfExists('sap_sales_employees');
        Schema::table('sap_items', fn (Blueprint $table) => $table->dropColumn(['sap_item_group', 'serial_managed', 'sap_updated_on']));
        Schema::table('principals', fn (Blueprint $table) => $table->dropColumn(['sap_firm_code', 'sap_price_prefix']));
    }
};
