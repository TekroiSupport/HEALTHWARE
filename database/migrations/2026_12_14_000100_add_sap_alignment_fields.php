<?php

use App\Domain\Accounts\IndianState;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What SAP needs on customers and quotation lines (docs/SPEC.md section 19, decisions D22–D24):
 * the account's state as SAP's code, and each item's GST rate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sap_items', function (Blueprint $table) {
            $table->unsignedTinyInteger('gst_rate')->nullable()->after('cost');   // 0, 5 or 18
        });

        // states typed as names become SAP codes; anything not recognised is cleared, to be chosen again
        DB::table('accounts')->whereNotNull('state')->orderBy('id')->select(['id', 'state'])->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                $code = IndianState::exists($row->state) ? $row->state : IndianState::fromName($row->state);
                DB::table('accounts')->where('id', $row->id)->update(['state' => $code]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('sap_items', fn (Blueprint $table) => $table->dropColumn('gst_rate'));
    }
};
