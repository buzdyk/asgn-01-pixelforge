<?php

namespace App\Actions\Account;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Deletes an account by anonymizing its user row (ADR 0013). The row stays, so its generations
 * and charges stay. The personal data and each way to sign in go away, and the email is free.
 */
class AnonymizeUser
{
    public const NAME = 'Deleted user';

    public function handle(User $user): void
    {
        DB::transaction(function () use ($user) {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($locked->anonymized_at !== null) {
                return;
            }

            $email = $locked->email;

            $locked->forceFill([
                'name' => self::NAME,
                'email' => "deleted-{$locked->id}@invalid",
                'email_verified_at' => null,
                'password' => Str::random(64),
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'remember_token' => null,
                'anonymized_at' => now(),
            ])->save();

            $locked->passkeys()->delete();

            DB::table(config()->string('session.table'))->where('user_id', $locked->id)->delete();

            DB::table(config()->string('auth.passwords.users.table'))->where('email', $email)->delete();
        });
    }
}
