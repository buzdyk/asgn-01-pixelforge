#!/usr/bin/env bash
# Runs once each time the container is created (postCreateCommand). Each step can run twice.
set -euo pipefail

# Linear CLI (`linear`), reads LINEAR_API_KEY.
npm install -g @schpet/linear-cli

# The bind-mounted repo is owned by a different uid, so mark it safe or git refuses to run in it.
git config --global --get-all safe.directory | grep -qxF "$PWD" \
  || git config --global --add safe.directory "$PWD"

if [ -n "${GH_TOKEN:-}" ]; then
  gh auth setup-git
fi

# Commit author from GIT_USER_NAME / GIT_USER_EMAIL in .devcontainer/.env.
if [ -n "${GIT_USER_NAME:-}" ]; then git config --global user.name "$GIT_USER_NAME"; fi
if [ -n "${GIT_USER_EMAIL:-}" ]; then git config --global user.email "$GIT_USER_EMAIL"; fi

# Playwright with headless Chromium and its OS packages (through sudo), for page screenshots.
# Node comes from a devcontainer feature, which is installed after the Dockerfile, so this runs here.
npm install -g playwright@1.65.1
playwright install --with-deps chromium

# The app.
composer install --no-interaction
# confirm-modules-purge=false: no prompt when node_modules was installed by another pnpm or platform.
pnpm install --config.confirm-modules-purge=false
if [ ! -f .env ]; then cp .env.example .env; fi
if ! grep -Eq '^APP_KEY=.+' .env; then php artisan key:generate --ansi; fi
