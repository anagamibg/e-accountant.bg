<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('eik', 20)->unique();
            $table->string('vat_number', 20)->nullable();
            $table->string('city')->nullable();
            $table->string('address')->nullable();
            $table->string('mol')->nullable()->comment('Representative / managing officer');
            $table->string('notes', 1000)->nullable();
            $table->boolean('is_active')->default(true);

            // Bumped whenever imported data changes, used as a cache key suffix
            // so dashboard aggregates never serve stale numbers.
            $table->unsignedBigInteger('data_version')->default(1);

            // Accounts that closing entries are posted to. Postings against
            // these accounts are excluded from revenue and expense figures.
            $table->json('closing_account_prefixes')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index('is_active');
        });

        Schema::create('company_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role_in_company', 20);
            $table->timestamps();

            $table->unique(['company_id', 'user_id']);
            $table->index(['user_id', 'role_in_company']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_user');
        Schema::dropIfExists('companies');
    }
};
