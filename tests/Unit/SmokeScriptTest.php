<?php

namespace Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

// Runs scripts/smoke with a fake `curl` first on PATH: no network. The fake logs its arguments,
// one per line, and answers with the scripted status of the home page or of the webhook.
class SmokeScriptTest extends TestCase
{
    private const FAKE_CURL = <<<'SH'
        #!/bin/sh
        n=$(ls "$FAKE_CURL" | grep -c '^call-' || true)
        printf '%s\n' "$@" >"$FAKE_CURL/call-$((n + 1))"
        for arg; do url=$arg; done
        case $url in
          */webhooks/pixelforge) answer=$(cat "$FAKE_CURL/webhook") ;;
          *) answer=$(cat "$FAKE_CURL/home") ;;
        esac
        case $answer in
          error:*) printf 000; echo "curl: (28) Connection timed out after 10001 milliseconds" >&2; exit 28 ;;
          *) printf '%s' "$answer" ;;
        esac
        SH;

    private const BASE = 'https://promptedit-main-xxxx.laravel.cloud';

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir().'/smoke-test-'.bin2hex(random_bytes(6));
        mkdir("{$this->tmp}/bin", 0777, true);
        mkdir("{$this->tmp}/curl");
        file_put_contents("{$this->tmp}/bin/curl", self::FAKE_CURL);
        chmod("{$this->tmp}/bin/curl", 0755);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->tmp);
    }

    /** @return array<string, array{list<string>}> */
    public static function usageErrors(): array
    {
        return [
            'no argument' => [[]],
            'http' => [['http://promptedit-main-xxxx.laravel.cloud']],
            'no scheme' => [['promptedit-main-xxxx.laravel.cloud']],
            'https with no host' => [['https://']],
            'two arguments' => [[self::BASE, self::BASE]],
        ];
    }

    /** @param list<string> $args */
    #[DataProvider('usageErrors')]
    public function test_a_usage_error_exits_2_and_sends_no_request(array $args): void
    {
        $process = $this->smoke($args, home: '200', webhook: '400');

        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString('usage: scripts/smoke <base-url>', $process->getErrorOutput());
        $this->assertSame('', $process->getOutput());
        $this->assertSame([], $this->calls());
    }

    public function test_home_200_and_webhook_400_pass_and_print_the_webhook_url(): void
    {
        $process = $this->smoke([self::BASE.'//'], home: '200', webhook: '400');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame(
            "PASS home 200\nPASS webhook 400\nWebhook URL for Pixelforge: ".self::BASE."/webhooks/pixelforge\n",
            $process->getOutput(),
        );
    }

    public function test_the_requests_follow_no_redirect_time_out_after_10_seconds_and_send_no_signature(): void
    {
        $this->smoke([self::BASE.'/'], home: '200', webhook: '400');

        [$home, $webhook] = $this->calls();
        foreach ([$home, $webhook] as $args) {
            $this->assertNotContains('-L', $args);
            $this->assertNotContains('--location', $args);
            $this->assertNotContains('--retry', $args);
            $this->assertContains('--max-time', $args);
            $this->assertSame('10', $args[array_search('--max-time', $args, true) + 1]);
        }
        $this->assertSame(self::BASE.'/', end($home));
        $this->assertNotContains('POST', $home);
        $this->assertSame(self::BASE.'/webhooks/pixelforge', end($webhook));
        $this->assertSame('POST', $webhook[array_search('--request', $webhook, true) + 1]);
        $this->assertSame('{"type":"ping"}', $webhook[array_search('--data', $webhook, true) + 1]);
        $this->assertEmpty(preg_grep('/Pixelforge-Signature/i', $webhook));
    }

    /** @return array<string, array{string, string, string}> */
    public static function failures(): array
    {
        return [
            'home redirect' => ['301', '400', "FAIL home 301 redirect: use the final https URL\nPASS webhook 400\n"],
            'webhook redirect' => ['200', '308', "PASS home 200\nFAIL webhook 308 redirect: use the final https URL\n"],
            'webhook 404' => ['200', '404', "PASS home 200\nFAIL webhook 404 no POST route at /webhooks/pixelforge\n"],
            'webhook 405' => ['200', '405', "PASS home 200\nFAIL webhook 405 no POST route at /webhooks/pixelforge\n"],
            'webhook 419' => ['200', '419', "PASS home 200\nFAIL webhook 419 route is inside the web group (CSRF)\n"],
            'webhook 500' => ['200', '500', "PASS home 200\nFAIL webhook 500 is PIXELFORGE_WEBHOOK_SECRET set?\n"],
            'webhook 200' => ['200', '200', "PASS home 200\nFAIL webhook 200\n"],
            'home 500' => ['500', '400', "FAIL home 500\nPASS webhook 400\n"],
            'home 404' => ['404', '400', "FAIL home 404\nPASS webhook 400\n"],
            'curl error' => ['error:', 'error:', "FAIL home 000 curl: (28) Connection timed out after 10001 milliseconds\n"
                ."FAIL webhook 000 curl: (28) Connection timed out after 10001 milliseconds\n"],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_failed_check_prints_fail_with_its_hint_and_exits_1(string $home, string $webhook, string $output): void
    {
        $process = $this->smoke([self::BASE], home: $home, webhook: $webhook);

        $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame($output, $process->getOutput());
        $this->assertCount(2, $this->calls());
    }

    /** @param list<string> $args */
    private function smoke(array $args, string $home, string $webhook): Process
    {
        file_put_contents("{$this->tmp}/curl/home", $home);
        file_put_contents("{$this->tmp}/curl/webhook", $webhook);

        // Runs the script by its path, so it needs its exec bit.
        $process = new Process([dirname(__DIR__, 2).'/scripts/smoke', ...$args], null, [
            'FAKE_CURL' => "{$this->tmp}/curl",
            'PATH' => "{$this->tmp}/bin:".getenv('PATH'),
        ]);
        $process->run();

        return $process;
    }

    /** @return list<list<string>> the arguments of each curl call, in order */
    private function calls(): array
    {
        $calls = [];
        for ($n = 1; is_file("{$this->tmp}/curl/call-{$n}"); $n++) {
            $calls[] = explode("\n", rtrim((string) file_get_contents("{$this->tmp}/curl/call-{$n}"), "\n"));
        }

        return $calls;
    }
}
