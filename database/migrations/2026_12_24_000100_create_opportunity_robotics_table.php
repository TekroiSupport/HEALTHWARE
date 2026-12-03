<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The robotic fields of an opportunity in the robotic pipeline, C1 to C5 (docs/SPEC.md section 7.4).
 * One row per robotic opportunity; the rest of the record is the ordinary opportunity.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opportunity_robotics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('opportunity_id')->unique()->constrained()->cascadeOnDelete();
            // C1
            $table->string('country', 60)->default('India');
            $table->string('city', 80);
            $table->string('city_type', 40)->nullable();          // lookup city_type
            $table->boolean('hotspot')->nullable();
            $table->foreignId('leader_id')->nullable()->constrained('users')->nullOnDelete();
            // C2
            $table->date('surgeon_discussion_on')->nullable();
            $table->string('surgeon_discussion_note', 500)->nullable();
            $table->string('user_name', 120)->nullable();
            $table->string('influencer', 120)->nullable();
            $table->string('gatekeeper', 120)->nullable();
            $table->string('decision_maker', 120)->nullable();
            $table->json('competition')->nullable();              // lookup robotic_competitor codes
            $table->string('risk_appetite', 40)->nullable();      // lookup rating_lmh
            $table->string('financial_capability', 40)->nullable();
            // C3
            $table->date('conviction_on')->nullable();
            $table->string('conviction_kind', 20)->nullable();    // Demo, Case video, CoE visit
            $table->string('doi', 40)->nullable();                // lookup doi_curve
            $table->foreignId('conviction_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('conviction_confirmed_at')->nullable();
            // C4
            $table->date('nego_surgeon_on')->nullable();
            $table->date('nego_purchase_on')->nullable();
            $table->date('nego_finance_on')->nullable();
            $table->unsignedTinyInteger('probability')->nullable(); // percent; default by stage [D9]
            $table->char('purchase_month', 7)->nullable();         // YYYY-MM
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opportunity_robotics');
    }
};
