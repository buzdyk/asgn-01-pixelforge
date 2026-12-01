# PixelForge

A Laravel 13 app built from the official Vue starter kit: Inertia 3, Vue 3 with TypeScript,
Tailwind, shadcn-vue and Fortify auth. It uses SQLite for now.

## Run the app in the devcontainer

The devcontainer has PHP 8.4, Composer, Node and pnpm. Open a shell in it with `make shell`.

The first time, install the dependencies, create `.env` and the SQLite database, and run the
migrations:

```bash
composer run setup
```

Then start the app:

```bash
composer run dev
```

This runs the PHP server, the queue worker, the log viewer and Vite. Open
<http://localhost:8000> in a browser on the host. From there you can register, log in and log
out.

The devcontainer publishes port 8000 (the PHP server) and port 5173 (Vite) to the host. It sets
`SERVER_HOST` and `VITE_HOST` to `0.0.0.0`, so both servers listen on all interfaces inside the
container only. A container created before this setting needs `make rebuild`, as does any change
to `.devcontainer/`.
Ports 8000 and 5173 must be free on the host, or `make shell` fails with "port is already
allocated": stop the other devcontainer, app or dev server that uses them first.

## Tests

```bash
php artisan test
```
