<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Region, Cluster, PIN and city mapping, user territory (docs/SPEC.md section 3.3)
 * and the dropdown lists (section 4.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('regions', function (Blueprint $table) {
            $table->id();
            $table->string('company', 10)->default('HWPL');
            $table->string('name', 50);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['company', 'name']);
        });

        Schema::create('clusters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('region_id')->constrained()->restrictOnDelete();
            $table->string('name', 50);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['region_id', 'name']);
        });

        Schema::create('pin_cluster_map', function (Blueprint $table) {
            $table->char('pin', 6)->primary();
            $table->foreignId('cluster_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('city_cluster_map', function (Blueprint $table) {
            $table->string('city', 80)->primary(); // normalised: lower case, single spaces
            $table->foreignId('cluster_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
        });

        // An RM covers regions; a Sales Exec or Clinical Apps engineer covers clusters.
        Schema::create('region_user', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('region_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'region_id']);
        });

        Schema::create('cluster_user', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cluster_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'cluster_id']);
        });

        Schema::create('lookups', function (Blueprint $table) {
            $table->id();
            $table->string('list', 40);
            $table->string('code', 40);
            $table->string('label', 100);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['list', 'code']);
            $table->index(['list', 'active', 'sort']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lookups');
        Schema::dropIfExists('cluster_user');
        Schema::dropIfExists('region_user');
        Schema::dropIfExists('city_cluster_map');
        Schema::dropIfExists('pin_cluster_map');
        Schema::dropIfExists('clusters');
        Schema::dropIfExists('regions');
    }
};
