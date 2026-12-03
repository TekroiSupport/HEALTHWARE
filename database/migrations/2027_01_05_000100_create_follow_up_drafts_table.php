<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Follow-up drafts (docs/SPEC.md section 14): drafted nightly for leads and opportunities that
 * went quiet; the owner sends, plans or dismisses each one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('follow_up_drafts', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->foreignId('lead_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('opportunity_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('doctor_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 10);                          // whatsapp | email | call | meeting
            $table->string('subject', 150);
            $table->text('message');
            $table->boolean('by_ai')->default(false);
            $table->json('facts');
            $table->unsignedSmallInteger('days_quiet');
            $table->string('status', 10)->default('pending');   // pending | sent | dismissed
            $table->string('dismiss_reason', 250)->nullable();
            $table->foreignId('activity_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('next_activity_id')->nullable()->constrained('activities')->nullOnDelete();
            $table->foreignId('message_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('escalated_at')->nullable();
            $table->timestamps();
            $table->index(['owner_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        // the follow-up messages to customers; off until approved (and, for WhatsApp, approved in WhatsApp Business)
        $now = now();
        DB::table('message_templates')->insert([
            ['company' => 'HWPL', 'code' => 'follow_up_whatsapp', 'title' => 'Follow-up (WhatsApp)', 'channel' => 'whatsapp', 'purpose' => 'customer', 'subject' => null,
                'body' => "Message from {{exec}}, Healthware:\n{{message}}", 'provider_name' => 'crm_follow_up', 'language' => 'en', 'active' => false, 'created_at' => $now, 'updated_at' => $now],
            ['company' => 'HWPL', 'code' => 'follow_up_email', 'title' => 'Follow-up (email)', 'channel' => 'email', 'purpose' => 'customer', 'subject' => '{{subject}}',
                'body' => '{{message}}', 'provider_name' => null, 'language' => 'en', 'active' => false, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        DB::table('message_templates')->whereIn('code', ['follow_up_whatsapp', 'follow_up_email'])->delete();
        Schema::dropIfExists('follow_up_drafts');
    }
};
