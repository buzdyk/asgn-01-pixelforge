<?php

// The in-process probes of scripts/prod-check. It boots the app of the current directory as
// public/index.php does, with the environment of the caller.
//   php scripts/prod-check-app.php request <METHOD> <URI> [<Header>: <value>]...
//       sends one request through the HTTP kernel; prints the status, the Location header (or an
//       empty line) and the body, one after the other
//   php scripts/prod-check-app.php bind-pixelforge
//       resolves the Pixelforge client; prints its class, or the message of the exception and
//       exits 1

use App\Pixelforge\Pixelforge;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

$command = $argv[1] ?? '';

if (! in_array($command, ['request', 'bind-pixelforge'], true) || ($command === 'request' && count($argv) < 4)) {
    fwrite(STDERR, "usage: prod-check-app.php request <METHOD> <URI> [<Header>: <value>]... | bind-pixelforge\n");
    exit(2);
}

$base = getcwd();

require $base.'/vendor/autoload.php';

/** @var Application $app */
$app = require $base.'/bootstrap/app.php';

if ($command === 'bind-pixelforge') {
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    try {
        echo get_class($app->make(Pixelforge::class)), "\n";
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
        exit(1);
    }

    exit(0);
}

$server = ['REMOTE_ADDR' => '10.0.0.1'];
foreach (array_slice($argv, 4) as $header) {
    [$name, $value] = array_map(trim(...), explode(':', $header, 2));
    $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
}

$content = $argv[2] === 'POST' ? '{}' : null;
if ($content !== null) {
    $server['CONTENT_TYPE'] = 'application/json';
}

$request = Request::create($argv[3], $argv[2], server: $server, content: $content);

$kernel = $app->make(Kernel::class);
$response = $kernel->handle($request);

echo $response->getStatusCode(), "\n";
echo $response->headers->get('Location', ''), "\n";
echo $response->getContent(), "\n";

$kernel->terminate($request, $response);
