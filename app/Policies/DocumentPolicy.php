<?php

namespace App\Policies;

use App\Models\Document;
use App\Models\User;

class DocumentPolicy
{
    public function update(User $user, Document $document): bool
    {
        return $user->isAdmin() || $document->created_by === $user->id;
    }

    public function submit(User $user, Document $document): bool
    {
        return $this->update($user, $document);
    }

    /**
     * Choosing the counterparties of a document by hand or restoring the automatic ones (milestone 22, part A5): the
     * administrator or the author, in every state (the metadata of the document does not change).
     */
    public function counterparty(User $user, Document $document): bool
    {
        return $this->update($user, $document);
    }

    /**
     * Asking the document assistant for a summary and saving the summary (milestone 25, decision 1A): the administrator
     * or the author, in every state (the summary describes the document for the search, it is not approved content).
     */
    public function summary(User $user, Document $document): bool
    {
        return $this->update($user, $document);
    }

    /**
     * Adding or removing a link between two documents (milestone 18): the administrator or the author of either;
     * the caller made sure the user may open both. Allowed in every state, a link is not the document's content.
     */
    public function link(User $user, Document $document, Document $other): bool
    {
        return $this->update($user, $document) || $this->update($user, $other);
    }
}
