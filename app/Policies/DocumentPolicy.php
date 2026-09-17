<?php

namespace App\Policies;

use App\Models\Document;
use App\Models\User;

/**
 * Access rules for a document a customer uploaded.
 *
 * Unlike an import, which only staff may put there, a document belongs to
 * whoever the company belongs to: the customer uploads it and the accountant
 * works from it, so both see the same folder.
 */
class DocumentPolicy
{
    public function view(User $user, Document $document): bool
    {
        return $user->can('view', $document->company);
    }

    public function download(User $user, Document $document): bool
    {
        return $this->view($user, $document);
    }

    /**
     * Whether this person may take the document back out of the folder.
     *
     * The customer who uploaded it may, because the usual reason to delete
     * one is that the wrong file went up a minute ago. Anyone else would be
     * removing someone else's paperwork, which is the accountant's call.
     */
    public function delete(User $user, Document $document): bool
    {
        if ($user->can('upload', $document->company)) {
            return true;
        }

        return $document->uploaded_by === $user->getKey()
            && $user->can('uploadDocuments', $document->company);
    }
}
