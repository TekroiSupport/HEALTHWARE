<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Role, reporting line and second factor for every user (docs/SPEC.md sections 3.1 to 3.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 10)->default('EXEC')->index();
            $table->json('approver_roles')->nullable();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('mobile', 15)->nullable();
            $table->unsignedInteger('sap_slp_code')->nullable()->index();
            $table->string('dealer_card_code', 15)->nullable()->index();
            $table->string('company', 10)->default('HWPL');
            $table->boolean('active')->default(true);
            $table->text('two_factor_secret')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->unsignedBigInteger('two_factor_last_step')->nullable();
            $table->timestamp('last_login_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('manager_id');
            $table->dropIndex(['role']);
            $table->dropIndex(['sap_slp_code']);
            $table->dropIndex(['dealer_card_code']);
            $table->dropColumn([
                'role', 'approver_roles', 'mobile', 'sap_slp_code', 'dealer_card_code', 'company', 'active',
                'two_factor_secret', 'two_factor_confirmed_at', 'two_factor_last_step', 'last_login_at',
            ]);
        });
    }
};
