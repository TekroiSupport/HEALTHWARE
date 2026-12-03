<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Library (docs/SPEC.md section 23.6): items with their versions, downloads, pins for
 * offline use, and links shared with doctors.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('library_items', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('type', 30);                           // LibraryAccess::TYPES, lookup library_type
            $table->string('title', 150);
            $table->foreignId('principal_id')->nullable()->constrained()->nullOnDelete();
            $table->string('product', 40)->nullable();            // lookup product_category
            $table->json('languages');                            // lookup language codes
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company', 'type', 'retired_at']);
        });

        Schema::create('library_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('library_item_id')->constrained()->cascadeOnDelete();
            $table->string('version', 20);
            $table->string('file_path', 255);
            $table->string('file_name', 150);
            $table->string('mime', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->string('notes', 500)->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['library_item_id', 'version']);
        });

        Schema::create('library_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('library_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('library_version_id')->constrained()->cascadeOnDelete();
            $table->foreignId('doctor_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 10);                        // whatsapp | email
            $table->string('token', 64)->unique();
            $table->timestamp('expires_at');
            $table->foreignId('shared_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['doctor_id', 'created_at']);
        });

        Schema::create('library_downloads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('library_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('library_version_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('library_share_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['library_item_id', 'created_at']);
        });

        Schema::create('library_pins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('library_item_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'library_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_pins');
        Schema::dropIfExists('library_downloads');
        Schema::dropIfExists('library_shares');
        Schema::dropIfExists('library_versions');
        Schema::dropIfExists('library_items');
    }
};
