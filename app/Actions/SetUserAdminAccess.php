<?php

namespace App\Actions;

use App\Models\User;

class SetUserAdminAccess
{
    public function execute(User $user, bool $isAdmin): void
    {
        if ($user->is_admin !== $isAdmin) {
            $user->forceFill(['is_admin' => $isAdmin])->save();
        }
    }
}
