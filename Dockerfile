# The production image (compose.prod.yaml, ADR 0001): FrankenPHP serves the app over https with
# its built-in Caddy, and the same image runs the queue worker and the scheduler.

# PHP 8.4 with the extensions of the devcontainer, plus opcache and pcntl (queue:work signals).
FROM dunglas/frankenphp:1-php8.4-bookworm AS base
RUN install-php-extensions bcmath intl opcache pcntl pdo_pgsql pgsql zip \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
WORKDIR /app

# The app with its production Composer packages.
FROM base AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress
COPY . .
RUN composer dump-autoload --no-dev --optimize --no-interaction

# The Vite build runs `php artisan wayfinder:generate` (its output is gitignored), so this stage
# has PHP and vendor/ as well as Node and pnpm. It needs no .env and no database.
FROM vendor AS assets
COPY --from=node:26-bookworm-slim /usr/local/bin/node /usr/local/bin/node
COPY --from=node:26-bookworm-slim /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && npm install --global pnpm@12
RUN pnpm install --frozen-lockfile && pnpm run build

# The final image: no Node, no node_modules, no dev packages.
FROM base
COPY --from=vendor /app /app
COPY --from=assets /app/public/build /app/public/build
COPY docker/entrypoint.sh /usr/local/bin/app-entrypoint
ENTRYPOINT ["app-entrypoint"]
CMD ["serve"]
