<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Screening;
use App\Models\User;

final class ScreeningPolicy
{
    public function view(User $user, Screening $screening): bool
    {
        return $screening->user_id === $user->id;
    }
}
