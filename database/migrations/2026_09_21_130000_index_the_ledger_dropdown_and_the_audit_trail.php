<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Three indexes the screens actually ask for, and one they never did.
 *
 * The full-text index over the ledger's free-text columns was never queried:
 * the search box matches with a leading wildcard, which no index of any kind
 * can serve, and the search is already narrowed to one company and one date
 * range before it runs. What it did cost was write time on the largest table
 * in the portal, on the path a 50,000-row import takes — and InnoDB keeps
 * full-text deletes in a table of its own that is only reclaimed by OPTIMIZE,
 * so re-parsing a file during parser work made it grow and never shrink.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ledger_entries', function (Blueprint $table): void {
            // The document-type dropdown on every ledger page, which was
            // otherwise a temporary table over the company's whole ledger
            // followed by a filesort.
            $table->index(['company_id', 'doc_type'], 'ledger_company_doctype_idx');
        });

        if ($this->hasFullText()) {
            Schema::table('ledger_entries', function (Blueprint $table): void {
                $table->dropFullText('ledger_fulltext_idx');
            });
        }

        Schema::table('activity_log', function (Blueprint $table): void {
            // activitylog:clean --days=365, and the audit screen's ordering.
            $table->index('created_at', 'activity_log_created_at_idx');
            // The list of events the audit screen offers as a filter.
            $table->index('event', 'activity_log_event_idx');
        });
    }

    public function down(): void
    {
        Schema::table('ledger_entries', function (Blueprint $table): void {
            $table->dropIndex('ledger_company_doctype_idx');
        });

        if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('ledger_entries', function (Blueprint $table): void {
                $table->fullText(['comment', 'contra_analytic', 'leading_analytic'], 'ledger_fulltext_idx');
            });
        }

        Schema::table('activity_log', function (Blueprint $table): void {
            $table->dropIndex('activity_log_created_at_idx');
            $table->dropIndex('activity_log_event_idx');
        });
    }

    /** It was only ever created on MariaDB and MySQL; see the original migration. */
    private function hasFullText(): bool
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return false;
        }

        return collect(Schema::getIndexes('ledger_entries'))
            ->contains(fn (array $index): bool => $index['name'] === 'ledger_fulltext_idx');
    }
};
