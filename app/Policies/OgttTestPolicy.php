<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\OgttTest;
use App\Models\User;

final class OgttTestPolicy
{
    public function view(User $user, OgttTest $ogttTest): bool
    {
        return $ogttTest->user_id === $user->id;
    }

    public function update(User $user, OgttTest $ogttTest): bool
    {
        return $ogttTest->user_id === $user->id;
    }
}
