<?php

// The Postgres step of scripts/worktree.sh and scripts/worktree-remove.sh, over PDO.
//   php scripts/worktree-db.php list           prints each database named pixelforge_*, one a line
//   php scripts/worktree-db.php create <name>  creates <name> unless it exists; prints "created" or "exists"
//   php scripts/worktree-db.php drop <name>    drops <name> if it exists
// Connects with DB_HOST, DB_PORT, DB_USERNAME and DB_PASSWORD from the environment.
// Exits 3 when it cannot connect, 1 on any other error, with the reason on stderr.

$command = $argv[1] ?? '';
$name = $argv[2] ?? null;

if (! in_array($command, ['list', 'create', 'drop'], true) || ($command !== 'list' && $name === null)) {
    fwrite(STDERR, "usage: worktree-db.php list | create <name> | drop <name>\n");
    exit(1);
}
// The scripts only make names of [a-z0-9_], so a quoted identifier needs no escaping.
if ($name !== null && ! preg_match('/^[a-z0-9_]{1,63}$/', $name)) {
    fwrite(STDERR, "worktree-db: bad database name {$name}\n");
    exit(1);
}

$env = fn (string $key, string $default) => ($value = getenv($key)) === false || $value === '' ? $default : $value;

try {
    $pdo = new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=postgres;connect_timeout=5', $env('DB_HOST', '127.0.0.1'), $env('DB_PORT', '5432')),
        $env('DB_USERNAME', 'root'),
        getenv('DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
} catch (PDOException $e) {
    fwrite(STDERR, "worktree-db: cannot connect to Postgres: {$e->getMessage()}\n");
    exit(3);
}

try {
    switch ($command) {
        case 'list':
            $names = $pdo->query("select datname from pg_database where datname like 'pixelforge\\_%' order by datname")
                ->fetchAll(PDO::FETCH_COLUMN);
            foreach ($names as $database) {
                echo $database, "\n";
            }
            break;
        case 'create':
            $exists = $pdo->prepare('select 1 from pg_database where datname = ?');
            $exists->execute([$name]);
            if ($exists->fetchColumn()) {
                echo "exists\n";
            } else {
                $pdo->exec("create database \"{$name}\"");
                echo "created\n";
            }
            break;
        case 'drop':
            // FORCE ends the sessions of a dev server or tinker that still uses it.
            $pdo->exec("drop database if exists \"{$name}\" with (force)");
            break;
    }
} catch (PDOException $e) {
    fwrite(STDERR, "worktree-db: {$command} {$name}: {$e->getMessage()}\n");
    exit(1);
}
