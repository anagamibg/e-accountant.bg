<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The customer's own documents: invoices, till reports, contracts.
 *
 * Deliberately separate from `imports`. An import is read into figures and
 * has a lifecycle — parsed, published, superseded; a document is a file kept
 * for the accountant to work from, and nothing about it is ever parsed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();

            $table->string('type', 30)->index();

            // The month the document belongs to, chosen on upload. It is what
            // the folders are built from, so it is never null.
            $table->unsignedSmallInteger('period_year');
            $table->unsignedTinyInteger('period_month');

            $table->string('original_filename');
            $table->string('file_path');
            $table->unsignedBigInteger('file_size');
            $table->string('file_hash', 64);
            $table->string('mime_type', 150)->nullable();

            // One message to the accountant, kept with the file it is about.
            $table->text('note')->nullable();

            $table->timestamps();

            $table->index(['company_id', 'period_year', 'period_month']);
            $table->index(['company_id', 'file_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documents');
    }
};
