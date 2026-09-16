<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();

            $table->string('source_system', 20);
            $table->string('report_type', 30);
            $table->string('status', 20)->index();

            // Reporting month chosen by the accountant on upload.
            $table->unsignedSmallInteger('period_year');
            $table->unsignedTinyInteger('period_month');

            // Period actually covered by the file, read from its header.
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();

            $table->string('detected_company_name')->nullable();
            $table->string('detected_eik', 20)->nullable();
            $table->string('currency', 3)->default('EUR');

            $table->string('original_filename');
            $table->string('file_path');
            $table->unsignedBigInteger('file_size');
            $table->string('file_hash', 64);
            $table->unsignedSmallInteger('parser_version')->default(1);

            $table->unsignedInteger('row_count')->default(0);
            $table->json('summary')->nullable()->comment('Totals and validation checks shown in preview');
            $table->json('header_map')->nullable()->comment('Resolved column indexes by header label');
            $table->text('error_message')->nullable();

            $table->foreignId('superseded_by_id')->nullable()->constrained('imports')->nullOnDelete();
            $table->timestamp('imported_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'report_type', 'status']);
            $table->index(['company_id', 'period_year', 'period_month']);
            $table->index(['company_id', 'file_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imports');
    }
};
