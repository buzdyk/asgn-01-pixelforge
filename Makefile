DEVCONTAINER := npx -y @devcontainers/cli
WS := --workspace-folder .

.PHONY: rebuild shell worktree

# Recreate the devcontainer from scratch (picks up .env / config changes).
rebuild:
	$(DEVCONTAINER) up $(WS) --remove-existing-container

# Open a shell in the devcontainer, starting it first if needed.
shell:
	@$(DEVCONTAINER) up $(WS) > /dev/null
	$(DEVCONTAINER) exec $(WS) bash

# Create .worktrees/$(NAME) on $(BRANCH) off $(BASE). See scripts/worktree.sh.
worktree:
	@timeout 600 scripts/worktree.sh
