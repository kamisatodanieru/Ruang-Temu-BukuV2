<?php

namespace App\Policies;

use App\Models\AdminApprovalRequest;
use App\Models\User;

class AdminApprovalRequestPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->isAdmin();
    }

    public function approve(User $actor, AdminApprovalRequest $approval): bool
    {
        return $actor->isAdmin()
            && $actor->isActive()
            && $approval->isPending()
            && $actor->id !== $approval->maker_id
            && ($approval->target_user_id === null || $actor->id !== $approval->target_user_id);
    }

    public function reject(User $actor, AdminApprovalRequest $approval): bool
    {
        return $this->approve($actor, $approval);
    }

    public function cancel(User $actor, AdminApprovalRequest $approval): bool
    {
        return $actor->isAdmin()
            && $approval->isPending()
            && $actor->id === $approval->maker_id;
    }
}
