<?php

namespace App\Console\Commands;

use Dotenv\Dotenv;
use Illuminate\Console\Command;

/**
 * A step of composer setup: a fresh clone gets a webhook secret for the fake Pixelforge driver.
 * A secret that .env already has is never overwritten, and the new one is never printed.
 */
class GeneratePixelforgeWebhookSecretCommand extends Command
{
    private const KEY = 'PIXELFORGE_WEBHOOK_SECRET';

    protected $signature = 'pixelforge:webhook-secret';

    protected $description = 'Write a random PIXELFORGE_WEBHOOK_SECRET to .env when it has none';

    public function handle(): int
    {
        $path = $this->laravel->environmentFilePath();
        $contents = is_file($path) ? file_get_contents($path) : false;

        if ($contents === false) {
            $this->components->error("No .env file at {$path}.");

            return self::FAILURE;
        }

        if ((Dotenv::parse($contents)[self::KEY] ?? '') !== '') {
            $this->components->info(self::KEY.' is already set. .env is unchanged.');

            return self::SUCCESS;
        }

        $line = self::KEY.'=whsec_'.bin2hex(random_bytes(32));
        $pattern = '/^'.self::KEY.'=.*$/m';

        $contents = preg_match($pattern, $contents) === 1
            ? (string) preg_replace_callback($pattern, fn (): string => $line, $contents, 1)
            : rtrim($contents, "\n")."\n{$line}\n";

        file_put_contents($path, $contents);

        $this->components->info('Wrote a random '.self::KEY.' to .env.');

        return self::SUCCESS;
    }
}
