<?php

namespace Tests\Feature;

use Dotenv\Dotenv;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

class EnvExampleTest extends TestCase
{
    public function test_each_key_that_config_reads_is_in_env_example(): void
    {
        $example = file_get_contents(base_path('.env.example'));

        $keys = [];
        foreach (Finder::create()->files()->in(config_path())->name('*.php') as $file) {
            $keys = [...$keys, ...$this->keysRead($file->getContents())];
        }

        $this->assertNotEmpty($keys);
        foreach (array_unique($keys) as $key) {
            // A commented line lists an optional key whose default fits the app.
            $this->assertMatchesRegularExpression("/^(# )?{$key}=/m", $example, "{$key} is not in .env.example");
        }
    }

    public function test_a_commented_out_env_call_reads_no_key(): void
    {
        $php = "'url' => env('DB_URL'),\n// 'encrypt' => env('DB_ENCRYPT', 'yes'),\n'path' => env(\n    'SESSION_PATH',\n),";

        $this->assertSame(['DB_URL', 'SESSION_PATH'], $this->keysRead($php));
    }

    public function test_only_config_calls_env(): void
    {
        $files = Finder::create()->files()->name('*.php')
            ->in(array_map(base_path(...), ['app', 'bootstrap', 'database', 'resources', 'routes']))
            ->exclude('cache');

        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression('/(?<![\w>:$])env\(/', $file->getContents(), "{$file->getRelativePathname()} calls env()");
        }
    }

    public function test_pixelforge_config_from_env_example(): void
    {
        $values = Dotenv::parse(file_get_contents(base_path('.env.example')));
        $keys = ['PIXELFORGE_DRIVER', 'PIXELFORGE_BASE_URL', 'PIXELFORGE_API_KEY', 'PIXELFORGE_WEBHOOK_SECRET'];
        $saved = array_map(fn (string $key) => $_SERVER[$key] ?? null, array_combine($keys, $keys));

        try {
            foreach ($keys as $key) {
                $_SERVER[$key] = $values[$key];
            }
            $config = (require config_path('services.php'))['pixelforge'];
        } finally {
            foreach ($saved as $key => $value) {
                if ($value === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $value;
                }
            }
        }

        $this->assertSame([
            'driver' => 'fake',
            'base_url' => 'https://pixelforge.promptedit.dev/v1',
            'api_key' => '',
            'webhook_secret' => '',
            'connect_timeout' => 5,
            'timeout' => 15,
        ], $config);
    }

    public function test_tests_use_the_fake_pixelforge_driver(): void
    {
        $this->assertSame('fake', config('services.pixelforge.driver'));
    }

    /** @return list<string> */
    private function keysRead(string $php): array
    {
        // A commented-out line reads nothing, so it needs no key.
        preg_match_all("/^(?!\s*\/\/).*?\benv\(\s*'([A-Z0-9_]+)'/m", $php, $matches);

        return $matches[1];
    }
}
