<?php

namespace App\Console\Commands;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Makes a login with a generated password, for example the demo user of a fresh production deploy.
 * It validates with the rules of registration, and prints the password once; it never logs it.
 */
class CreateUserCommand extends Command
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Str::password() does not guarantee both upper and lower case, so a candidate can fail the
     * production rules; the command makes a new one, up to this many tries.
     */
    private const PASSWORD_TRIES = 5;

    private const PASSWORD_LENGTH = 24;

    protected $signature = 'app:create-user {email} {--name=}';

    protected $description = 'Create a user with a generated password and print the password once';

    public function handle(): int
    {
        $email = (string) $this->argument('email');
        $name = $this->option('name');
        $profile = [
            'name' => is_string($name) && $name !== '' ? $name : Str::before($email, '@'),
            'email' => $email,
        ];

        $validator = Validator::make($profile, $this->profileRules());

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->components->error($message);
            }
            $this->components->error('No user was created.');

            return self::FAILURE;
        }

        $password = $this->generatePassword();

        if ($password === null) {
            $this->components->error('No generated password passed the password rules in '.self::PASSWORD_TRIES.' tries. No user was created.');

            return self::FAILURE;
        }

        User::create([...$profile, 'password' => $password]);

        $this->components->info('Created the user. The password is shown only once.');
        // Raw: the console formatter would read \<, \> and </> in a password as markup and change it.
        $this->output->writeln("Email:    {$email}", OutputInterface::OUTPUT_RAW);
        $this->output->writeln("Password: {$password}", OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }

    private function generatePassword(): ?string
    {
        for ($try = 0; $try < self::PASSWORD_TRIES; $try++) {
            $candidate = $this->candidatePassword();

            $passes = Validator::make(
                ['password' => $candidate, 'password_confirmation' => $candidate],
                ['password' => $this->passwordRules()],
            )->passes();

            if ($passes) {
                return $candidate;
            }
        }

        return null;
    }

    protected function candidatePassword(): string
    {
        return Str::password(self::PASSWORD_LENGTH);
    }
}
