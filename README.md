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
<http://localhost:8000>. From there you can register, log in and log out.

## Tests

```bash
php artisan test
```
