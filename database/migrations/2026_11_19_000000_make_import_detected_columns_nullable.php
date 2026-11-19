<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Large uploads defer report sniffing to ParseImportJob so the web worker never
 * parses multi-megabyte PDFs or HTML-as-.xls files inline during POST upload.
 * Until the job detects the report, source_system and report_type remain null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imports', function (Blueprint $table) {
            $table->string('source_system', 20)->nullable()->change();
            $table->string('report_type', 30)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('imports', function (Blueprint $table) {
            $table->string('source_system', 20)->nullable(false)->change();
            $table->string('report_type', 30)->nullable(false)->change();
        });
    }
};
