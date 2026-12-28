<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Lookup tables of the fixture specs.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 64)->default('');
            $table->string('name');
            $table->timestamps();
            $table->index(['tenant_id', 'name']);
        });
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 64)->default('');
            $table->foreignId('company_id')->constrained('companies');
            $table->string('name');
            $table->timestamps();
            $table->index(['tenant_id', 'company_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branches');
        Schema::dropIfExists('companies');
    }
};
