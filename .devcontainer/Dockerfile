# Ubuntu 24.04: the ondrej/php PPA has no PHP 8.4 builds for 26.04, the image's current `ubuntu` tag.
FROM mcr.microsoft.com/devcontainers/base:ubuntu-24.04

# UTF-8 locale (C.utf8 ships with the image). Without it LANG is empty, and tmux draws every
# non-ASCII character, such as Claude Code's logo and box lines, as `_`.
ENV LANG=C.UTF-8 LC_ALL=C.UTF-8

RUN apt-get update \
 && apt-get install -y --no-install-recommends tmux \
 && rm -rf /var/lib/apt/lists/*

# PHP 8.4 CLI with the extensions of the Laravel Vue starter kit, pdo_pgsql for the postgres
# service of docker-compose.yml, plus Composer. php8.4-cli has pcntl and posix built in: the race
# tests fork (ADR 0023).
RUN apt-get update \
 && apt-get install -y --no-install-recommends software-properties-common unzip \
 && add-apt-repository -y ppa:ondrej/php \
 && apt-get install -y --no-install-recommends \
      php8.4-cli php8.4-bcmath php8.4-curl php8.4-intl php8.4-mbstring \
      php8.4-pgsql php8.4-sqlite3 php8.4-xml php8.4-zip \
 && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# Claude Code (native installer) for the non-root user; lands in ~/.local/bin.
USER vscode
RUN curl -fsSL https://claude.ai/install.sh | bash
ENV PATH="/home/vscode/.local/bin:${PATH}"

# Laravel installer (`laravel new`), linked into ~/.local/bin.
RUN composer global require --no-interaction laravel/installer \
 && ln -s "$(composer config --global home)/vendor/bin/laravel" /home/vscode/.local/bin/laravel

# Two-line prompt: git branch in green, then cwd and $.
RUN cat >> /home/vscode/.bashrc <<'EOF'

__set_prompt() {
    __git_branch=$(git symbolic-ref --short HEAD 2>/dev/null || git rev-parse --short HEAD 2>/dev/null)
    if [ -n "$__git_branch" ]; then
        PS1='\[\e[0;32m\]${__git_branch}\[\e[0m\]\n\w\$ '
    else
        PS1='\w\$ '
    fi
}
PROMPT_COMMAND="__set_prompt${PROMPT_COMMAND:+; $PROMPT_COMMAND}"
EOF
USER root
