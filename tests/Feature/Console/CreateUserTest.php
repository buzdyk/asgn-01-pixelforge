<?php

use App\Console\Commands\CreateUserCommand;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rules\Password;

/**
 * Runs the command and returns its exit code, its output, and the password that it printed.
 *
 * @param  array<string, string>  $parameters
 * @return array{0: int, 1: string, 2: string|null}
 */
function createUser(array $parameters): array
{
    $exitCode = Artisan::call('app:create-user', $parameters);
    $output = Artisan::output();

    return [$exitCode, $output, preg_match('/^Password: (\S+)$/m', $output, $match) === 1 ? $match[1] : null];
}

test('a new email gets a user with a random 24-character password, printed once', function () {
    [$exitCode, $output, $password] = createUser(['email' => 'demo@example.com']);

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Email:    demo@example.com')
        ->and($password)->toBeString()->toHaveLength(24)
        ->and(substr_count($output, (string) $password))->toBe(1);

    $user = User::sole();

    expect($user->email)->toBe('demo@example.com')
        ->and($user->name)->toBe('demo')
        ->and($user->email_verified_at)->toBeNull()
        ->and($user->password)->not->toBe($password)
        ->and(Hash::check((string) $password, $user->password))->toBeTrue();
});

test('the name option names the user', function () {
    [$exitCode] = createUser(['email' => 'demo@example.com', '--name' => 'Demo User']);

    expect($exitCode)->toBe(0)
        ->and(User::sole()->name)->toBe('Demo User');
});

test('an email that exists changes nothing', function () {
    $user = User::factory()->create(['email' => 'demo@example.com', 'name' => 'Existing']);
    $hash = $user->password;

    [$exitCode, $output, $password] = createUser(['email' => 'demo@example.com', '--name' => 'Other']);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('The email has already been taken.')
        ->and($password)->toBeNull()
        ->and(User::count())->toBe(1);

    $user->refresh();

    expect($user->name)->toBe('Existing')
        ->and($user->password)->toBe($hash);
});

test('an invalid email creates nothing', function (string $email) {
    [$exitCode, $output, $password] = createUser(['email' => $email]);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('No user was created.')
        ->and($password)->toBeNull()
        ->and(User::count())->toBe(0);
})->with([
    'not an email' => 'not-an-email',
    'the placeholder of a deleted account' => 'deleted-42@users.invalid',
]);

test('a candidate that fails the password rules is replaced by a new one', function () {
    $calls = 0;
    Password::defaults(function () use (&$calls): Password {
        return Password::min(8)->rules([
            function (string $attribute, mixed $value, Closure $fail) use (&$calls): void {
                if (++$calls === 1) {
                    $fail('The first candidate fails.');
                }
            },
        ]);
    });

    [$exitCode, , $password] = createUser(['email' => 'demo@example.com']);

    expect($exitCode)->toBe(0)
        ->and($calls)->toBe(2)
        ->and(Hash::check((string) $password, User::sole()->password))->toBeTrue();
});

test('no user is created when no candidate passes the password rules within the bound', function () {
    // Str::password(24) never reaches 25 characters.
    Password::defaults(fn (): Password => Password::min(25));

    [$exitCode, $output, $password] = createUser(['email' => 'demo@example.com']);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('in 5 tries')
        ->and($password)->toBeNull()
        ->and(User::count())->toBe(0);
});

test('in production it runs with no --force, passes the production rules, and never logs the password', function () {
    $this->app['env'] = 'production';

    Http::preventStrayRequests();
    // A range of the HIBP API (https://haveibeenpwned.com/API/v3#SearchingPwnedPasswordsByRange):
    // hash suffixes with counts, none of them a 24-character random password.
    Http::fake(['api.pwnedpasswords.com/range/*' => Http::response(
        "0018A45C4D1DEF81644B54AB7F969B88D65:1\r\n00D4F6E8FA6EECAD2A3AA415EEC418D38EC:2\r\n",
    )]);

    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });

    [$exitCode, , $password] = createUser(['email' => 'demo@example.com']);

    expect($exitCode)->toBe(0)
        ->and($password)->toBeString()->toHaveLength(24)
        ->toMatch('/[a-z]/')->toMatch('/[A-Z]/')->toMatch('/\d/')->toMatch('/[^a-zA-Z\d]/');

    $hash = strtoupper(sha1((string) $password));
    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.pwnedpasswords.com/range/'.substr($hash, 0, 5));
    Http::assertNotSent(fn ($request): bool => str_contains($request->url().$request->body(), (string) $password));

    expect(Hash::check((string) $password, User::sole()->password))->toBeTrue();

    foreach ($logged as $line) {
        expect($line)->not->toContain((string) $password);
    }
});

test('a password with console markup in it is printed as it is stored', function () {
    $markup = 'Ab1\\<x</>y\\>z-Qr7*Tu9!Wv';
    app(Kernel::class)->registerCommand(new class($markup) extends CreateUserCommand
    {
        public function __construct(private string $candidate)
        {
            parent::__construct();
        }

        protected function candidatePassword(): string
        {
            return $this->candidate;
        }
    });

    [$exitCode, , $password] = createUser(['email' => 'demo@example.com']);

    expect($exitCode)->toBe(0)
        ->and($password)->toBe($markup)
        ->and(Hash::check((string) $password, User::sole()->password))->toBeTrue();
});
