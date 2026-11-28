<?php

namespace App\Actions;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\Validator;

class RegisterUser
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Validate and create a newly registered, verified user.
     *
     * @param  array<string, string>  $input
     */
    public function execute(array $input): User
    {
        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        $user = User::create([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => $input['password'],
        ]);

        $user->markEmailAsVerified();

        return $user;
    }
}
