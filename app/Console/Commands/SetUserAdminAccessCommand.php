<?php

namespace App\Console\Commands;

use App\Actions\SetUserAdminAccess;
use App\Models\User;
use Illuminate\Console\Command;

class SetUserAdminAccessCommand extends Command
{
    protected $signature = 'users:admin {email} {access : grant or revoke}';

    protected $description = 'Grant or revoke access to the admin report';

    public function handle(SetUserAdminAccess $setUserAdminAccess): int
    {
        $email = mb_strtolower((string) $this->argument('email'));
        $access = (string) $this->argument('access');

        if (! in_array($access, ['grant', 'revoke'], true)) {
            $this->components->error('Access must be either grant or revoke.');

            return self::INVALID;
        }

        $user = User::query()->where('email', $email)->first();

        if (! $user) {
            $this->components->error('No user exists with that email address.');

            return self::FAILURE;
        }

        $setUserAdminAccess->execute($user, $access === 'grant');
        $verb = $access === 'grant' ? 'granted to' : 'revoked from';
        $this->components->info("Admin report access {$verb} {$user->email}.");

        return self::SUCCESS;
    }
}
