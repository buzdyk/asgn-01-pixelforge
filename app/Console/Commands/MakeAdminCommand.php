<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * The one way, besides the seeder, to grant or revoke admin (ASGN-35). No form sets is_admin. It
 * runs on production with no --force: it changes one flag of one user. An anonymized user (ADR
 * 0013) cannot sign in, so it is treated as unknown.
 */
class MakeAdminCommand extends Command
{
    protected $signature = 'app:admin
        {email : The email of the user}
        {--revoke : Remove admin instead of granting it}';

    protected $description = 'Make a user an admin, or remove admin with --revoke';

    public function handle(): int
    {
        $email = Str::lower((string) $this->argument('email'));
        $user = User::query()
            ->where('email', $email)
            ->whereNull('anonymized_at')
            ->first();

        if ($user === null) {
            $this->components->error("No active user has the email {$email}. Nothing changed.");

            return self::FAILURE;
        }

        $admin = ! $this->option('revoke');
        $user->is_admin = $admin;
        $user->save();

        $this->components->info($admin
            ? "{$user->email} is an admin."
            : "{$user->email} is no longer an admin.");

        return self::SUCCESS;
    }
}
