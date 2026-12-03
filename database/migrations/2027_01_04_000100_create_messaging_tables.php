<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Messaging (docs/SPEC.md section 17): templates approved by HWPL, the log of every email and
 * WhatsApp message sent, and each person's choice of where their notifications also go.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_templates', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('code', 50);
            $table->string('title', 120);
            $table->string('channel', 10);
            $table->string('purpose', 10);
            $table->string('subject', 200)->nullable();
            $table->text('body');
            $table->string('provider_name', 512)->nullable();
            $table->string('language', 10)->default('en');
            $table->boolean('active')->default(false);
            $table->foreignId('approved_by')->nullable()->constrained('users');
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['company', 'code']);
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('channel', 10);
            $table->foreignId('message_template_id')->nullable()->constrained();
            $table->string('recipient_type', 10);
            $table->unsignedBigInteger('recipient_id');
            $table->string('recipient_name', 150);
            $table->string('address', 200);
            $table->string('subject', 200)->nullable();
            $table->text('body');
            $table->json('params')->nullable();
            $table->string('status', 10)->default('queued');
            $table->string('provider_ref', 200)->nullable()->index();
            $table->string('error', 300)->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users');
            $table->nullableMorphs('related');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
            $table->index(['company', 'created_at']);
            $table->index(['recipient_type', 'recipient_id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('notify_email')->default(false);
            $table->boolean('notify_whatsapp')->default(false);
        });

        // the template staff notifications use on WhatsApp; off until it is approved in WhatsApp Business
        DB::table('message_templates')->insert([
            'company' => 'HWPL', 'code' => 'staff_notification', 'title' => 'Staff notification', 'channel' => 'whatsapp', 'purpose' => 'staff',
            'body' => "Healthware CRM: {{title}}\n{{body}}\nOpen: {{link}}", 'provider_name' => 'crm_staff_notification', 'language' => 'en',
            'active' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['notify_email', 'notify_whatsapp']));
        Schema::dropIfExists('messages');
        Schema::dropIfExists('message_templates');
    }
};
