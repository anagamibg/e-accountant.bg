<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The two questions the portal asks the imports table over and over.
 *
 * "Which snapshot covers this month?" is asked once per month of the year a
 * dashboard draws, and "when did this company last publish, and what has it
 * covered?" once per row of the staff company list. Both were answered by
 * (company_id, report_type, status), which stops exactly where the selective
 * part of each question begins.
 *
 * The first index only helps once the whereDate() wrappers in
 * ActiveDataQuery are plain where(): a DATE() cast around period_to keeps the
 * column off the index however it is built.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imports', function (Blueprint $table): void {
            $table->index(
                ['company_id', 'report_type', 'status', 'period_to'],
                'imports_company_type_status_period_to_idx',
            );

            // The company list filters on status without naming a report
            // type, which the existing index cannot serve.
            $table->index(
                ['company_id', 'status', 'imported_at'],
                'imports_company_status_imported_at_idx',
            );

            // Five distinct values across the whole table, and a prefix of
            // neither index above: it costs write time and buys nothing.
            $table->dropIndex('imports_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('imports', function (Blueprint $table): void {
            $table->dropIndex('imports_company_type_status_period_to_idx');
            $table->dropIndex('imports_company_status_imported_at_idx');
            $table->index('status', 'imports_status_index');
        });
    }
};
