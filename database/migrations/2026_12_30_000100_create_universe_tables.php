<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Universe, the market master (docs/SPEC.md section 23.2): where each hospital's record came
 * from and whether it was verified, its procedures per month and installed equipment, the fit
 * rules Admin sets per principal, the scores they give, and saved segments.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->string('source', 12)->default('CRM');                    // CRM | FIELD | BOUGHT_LIST (SAP BP when it has a card code)
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('account_procedures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('procedure', 40);                                  // lookup procedure
            $table->unsignedSmallInteger('per_month');
            $table->timestamps();

            $table->unique(['account_id', 'procedure']);
            $table->index(['procedure', 'per_month']);
        });

        Schema::create('account_installs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('category', 40);                                   // lookup equipment_category
            $table->foreignId('principal_id')->nullable()->constrained()->nullOnDelete(); // ours
            $table->string('competitor', 40)->nullable();                     // lookup competitor
            $table->string('model', 80)->nullable();
            $table->unsignedSmallInteger('year')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['account_id', 'category']);
            $table->index(['category', 'competitor']);
        });

        Schema::create('fit_rules', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->foreignId('principal_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('version');
            $table->json('factors');
            $table->unsignedTinyInteger('prospect_at');
            $table->unsignedTinyInteger('watch_at');
            $table->date('effective_from');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['principal_id', 'version']);
        });

        Schema::create('account_fit_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('principal_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fit_rule_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('score');
            $table->json('reasons');
            $table->timestamps();

            $table->unique(['account_id', 'principal_id']);
            $table->index(['principal_id', 'score']);
        });

        Schema::create('universe_segments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->json('filters');
            $table->foreignId('principal_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('universe_segments');
        Schema::dropIfExists('account_fit_scores');
        Schema::dropIfExists('fit_rules');
        Schema::dropIfExists('account_installs');
        Schema::dropIfExists('account_procedures');
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('verified_by');
            $table->dropColumn(['source', 'verified_at']);
        });
    }
};
