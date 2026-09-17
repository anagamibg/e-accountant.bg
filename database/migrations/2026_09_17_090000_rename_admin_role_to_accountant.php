<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Renames the staff role from "admin" to "accountant".
 *
 * The portal calls these people accountants everywhere a human can read, and
 * the URL they work under is now /accountant. Leaving the stored value as
 * "admin" kept the ambiguity alive in the one place it does the most damage:
 * the role check that decides what someone may do.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('role', 'admin')->update(['role' => 'accountant']);
    }

    public function down(): void
    {
        DB::table('users')->where('role', 'accountant')->update(['role' => 'admin']);
    }
};
