<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Chart of accounts seen for a company, built up from imported reports.
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('name')->nullable();
            $table->unsignedTinyInteger('class')->nullable()->comment('First digit of the account code');
            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'class']);
        });

        // Synthetic trial balance: one row per account, a snapshot for a period.
        Schema::create('trial_balance_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('account_code', 20);
            $table->string('account_name')->nullable();
            $table->decimal('opening_debit', 16, 2)->default(0);
            $table->decimal('opening_credit', 16, 2)->default(0);
            $table->decimal('turnover_debit', 16, 2)->default(0);
            $table->decimal('turnover_credit', 16, 2)->default(0);
            $table->decimal('closing_debit', 16, 2)->default(0);
            $table->decimal('closing_credit', 16, 2)->default(0);
            $table->unsignedInteger('row_no')->default(0);

            $table->index(['import_id', 'account_code']);
            $table->index(['company_id', 'account_code']);
        });

        // Trial balance broken down by analytic dimension.
        Schema::create('analytical_balance_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('account_code', 20);
            $table->string('analytic_path', 500)->nullable();
            $table->json('analytic_levels')->nullable();
            $table->string('analytic_group')->nullable()->comment('First level of the analytic path');
            $table->string('analytic_name')->nullable()->comment('Last level of the analytic path');
            $table->decimal('opening_debit', 16, 2)->default(0);
            $table->decimal('opening_credit', 16, 2)->default(0);
            $table->decimal('turnover_debit', 16, 2)->default(0);
            $table->decimal('turnover_credit', 16, 2)->default(0);
            $table->decimal('closing_debit', 16, 2)->default(0);
            $table->decimal('closing_credit', 16, 2)->default(0);
            $table->unsignedInteger('row_no')->default(0);

            $table->index(['import_id', 'account_code']);
            $table->index(['company_id', 'account_code']);
        });

        // Chronological ledger: one row per posting line.
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();

            // Set when a newer import covers the same period, so that historic
            // rows stay downloadable but never double-count in aggregates.
            $table->foreignId('superseded_by_import_id')->nullable()->constrained('imports')->nullOnDelete();

            $table->string('account_code', 20);
            $table->date('entry_date');
            $table->string('doc_type', 20)->nullable();
            $table->string('doc_number', 50)->nullable();

            $table->decimal('qty_debit', 16, 3)->default(0);
            $table->decimal('qty_credit', 16, 3)->default(0);
            $table->decimal('qty_balance', 16, 3)->default(0);

            $table->string('contra_account_code', 20)->nullable();
            $table->string('contra_analytic', 500)->nullable();
            $table->string('leading_analytic', 500)->nullable();
            $table->text('comment')->nullable();

            $table->decimal('debit', 16, 2)->default(0);
            $table->decimal('credit', 16, 2)->default(0);
            $table->decimal('running_balance', 16, 2)->default(0);
            $table->unsignedInteger('row_no')->default(0);

            $table->index(['company_id', 'entry_date', 'account_code'], 'ledger_company_date_account_idx');
            $table->index(['company_id', 'account_code', 'entry_date'], 'ledger_company_account_date_idx');
            $table->index(['company_id', 'contra_account_code'], 'ledger_company_contra_idx');
            $table->index(['import_id', 'superseded_by_import_id'], 'ledger_import_superseded_idx');
        });

        // Full text search over free-text ledger columns (MariaDB/MySQL InnoDB).
        if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('ledger_entries', function (Blueprint $table) {
                $table->fullText(['comment', 'contra_analytic', 'leading_analytic'], 'ledger_fulltext_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('analytical_balance_lines');
        Schema::dropIfExists('trial_balance_lines');
        Schema::dropIfExists('accounts');
    }
};
