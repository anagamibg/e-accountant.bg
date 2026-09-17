<?php

namespace App\Policies;

use App\Enums\ImportStatus;
use App\Models\Import;
use App\Models\User;

/**
 * Access rules for an uploaded file and its parsed data.
 */
class ImportPolicy
{
    public function view(User $user, Import $import): bool
    {
        if (! $user->can('view', $import->company)) {
            return false;
        }

        // Anyone without upload rights on the company — customers, or any
        // staff member lacking an accountant assignment — only ever sees data
        // that is actually published.
        if (! $user->can('upload', $import->company)) {
            return $import->status === ImportStatus::Imported;
        }

        return true;
    }

    /** Downloading the original spreadsheet. */
    public function download(User $user, Import $import): bool
    {
        return $this->view($user, $import);
    }

    /**
     * Whether this person may publish uploads for the company.
     *
     * Whether a given upload is in Parsed state without blocking checks belongs
     * to ImportService::confirm() under lockForUpdate(): a superadmin passes
     * Gate::before, so a state check left here would not hold for them.
     */
    public function confirm(User $user, Import $import): bool
    {
        return $user->can('upload', $import->company);
    }

    /**
     * Whether this person may remove uploads for the company.
     *
     * Whether this particular upload may go is a different question, and it
     * belongs to the record: see Import::isNewestInChain(). A superadmin
     * passes every gate, so a rule left here would not hold for them.
     */
    public function delete(User $user, Import $import): bool
    {
        return $user->can('upload', $import->company);
    }
}
