<?php

use App\Enums\CompanyRole;
use App\Enums\UserRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Removes legacy company_user rows whose role_in_company contradicts the user's
 * global role, rows belonging to unknown/corrupted user roles, and rows left
 * behind for soft-deleted accounts or soft-deleted companies.
 *
 * Deleting mismatched rows is strictly fail-closed: an accountant carrying a
 * stale client pivot is never silently promoted into an uploader, and a client
 * carrying a stale accountant pivot loses the invalid row altogether.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('company_user')
            ->where(function ($outer): void {
                $outer->whereExists(function ($query): void {
                    $query->selectRaw('1')
                        ->from('users')
                        ->whereColumn('users.id', 'company_user.user_id')
                        ->where(function ($mismatch): void {
                            $mismatch->whereNotNull('users.deleted_at')
                                ->orWhereNotIn('users.role', UserRole::values())
                                ->orWhere(function ($client): void {
                                    $client->where('users.role', UserRole::Client->value)
                                        ->where('company_user.role_in_company', '!=', CompanyRole::Client->value);
                                })
                                ->orWhere(function ($staff): void {
                                    $staff->whereIn('users.role', [
                                        UserRole::Accountant->value,
                                        UserRole::Superadmin->value,
                                    ])->where('company_user.role_in_company', '!=', CompanyRole::Accountant->value);
                                });
                        });
                })->orWhereExists(function ($query): void {
                    $query->selectRaw('1')
                        ->from('companies')
                        ->whereColumn('companies.id', 'company_user.company_id')
                        ->whereNotNull('companies.deleted_at');
                });
            })
            ->delete();
    }

    public function down(): void
    {
        // Data cleanup cannot reconstruct invalid legacy pivot rows on rollback.
    }
};
