<?php

namespace App\Policies;

use App\Models\InboxItem;
use App\Models\User;

class InboxItemPolicy
{
    /**
     * Filing into a document: the admin, or the user the item is assigned to (an unassigned item only the admin).
     */
    public function convert(User $user, InboxItem $item): bool
    {
        return $user->isAdmin() || $item->isAssignedTo($user);
    }

    public function manage(User $user, InboxItem $item): bool
    {
        return $user->isAdmin();
    }
}
