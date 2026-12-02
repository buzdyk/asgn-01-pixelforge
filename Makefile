DEVCONTAINER := npx -y @devcontainers/cli
WS := --workspace-folder .

# The production stack, for the prod-* targets. Run them on the VPS, in the checkout (README "Deploy").
PROD := docker compose -f compose.prod.yaml
# The service of prod-logs and prod-restart; empty means all of them.
S ?=

.PHONY: rebuild shell worktree worktree-remove
.PHONY: prod-up prod-deploy prod-down prod-ps prod-logs prod-restart prod-shell prod-artisan prod-tinker prod-user prod-admin

# Recreate the devcontainer from scratch (picks up .env / config changes).
rebuild:
	$(DEVCONTAINER) up $(WS) --remove-existing-container

# Open a shell in the devcontainer, starting it first if needed.
shell:
	@$(DEVCONTAINER) up $(WS) > /dev/null
	$(DEVCONTAINER) exec $(WS) bash

# Create .worktrees/$(NAME) on $(BRANCH) off $(BASE), with its own databases. See scripts/worktree.sh.
worktree:
	@timeout 600 scripts/worktree.sh

# Drop the databases of .worktrees/$(NAME), then remove it. See scripts/worktree-remove.sh.
worktree-remove:
	@timeout 600 scripts/worktree-remove.sh

# --- Production, on the VPS ---

# Build the image and start the stack, or apply a changed .env.
prod-up:
	$(PROD) up -d --build

# Pull main and redeploy. The app runs the migrations before it serves.
prod-deploy:
	git pull --ff-only
	$(PROD) up -d --build

# Stop the stack. The database and the certificates stay in their volumes.
prod-down:
	$(PROD) down

# The services and their state.
prod-ps:
	$(PROD) ps

# Follow the logs: make prod-logs, or make prod-logs S=worker.
prod-logs:
	$(PROD) logs -f --tail=100 $(S)

# Restart without a rebuild: make prod-restart, or make prod-restart S=worker.
prod-restart:
	$(PROD) restart $(S)

# A shell in the app container.
prod-shell:
	$(PROD) exec app bash

# An artisan command: make prod-artisan A="migrate:status".
prod-artisan:
	$(PROD) exec app php artisan $(A)

prod-tinker:
	$(PROD) exec app php artisan tinker

# Make a login and print its password once: make prod-user EMAIL=demo@example.com.
prod-user:
	@test -n "$(EMAIL)" || { echo 'usage: make prod-user EMAIL=<email>' >&2; exit 2; }
	$(PROD) exec app php artisan app:create-user $(EMAIL)

# Make a user an admin: make prod-admin EMAIL=you@example.com.
prod-admin:
	@test -n "$(EMAIL)" || { echo 'usage: make prod-admin EMAIL=<email>' >&2; exit 2; }
	$(PROD) exec app php artisan app:admin $(EMAIL)
