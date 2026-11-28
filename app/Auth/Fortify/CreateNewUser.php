<?php

namespace App\Auth\Fortify;

use App\Actions\RegisterUser;
use App\Models\User;
use Laravel\Fortify\Contracts\CreatesNewUsers;

/**
 * Adapts Fortify's registration contract to the application's registration action.
 */
class CreateNewUser implements CreatesNewUsers
{
    public function __construct(private readonly RegisterUser $registerUser) {}

    /**
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        return $this->registerUser->execute($input);
    }
}
