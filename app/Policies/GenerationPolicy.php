<?php

namespace App\Policies;

use App\Models\Generation;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class GenerationPolicy
{
    /**
     * Only the owner sees a generation. Another user gets a 404, as for an unknown ID, so the
     * answer does not tell that the ID exists.
     */
    public function view(User $user, Generation $generation): Response
    {
        return $generation->user_id === $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
