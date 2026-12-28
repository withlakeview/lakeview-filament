<?php

declare(strict_types=1);

namespace Workbench\App\Policies;

use Workbench\App\Models\User;

class LessonPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->is_editor;
    }

    public function update(User $user): bool
    {
        return $user->is_editor;
    }
}
