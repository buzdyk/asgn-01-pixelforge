FROM mcr.microsoft.com/devcontainers/base:ubuntu

RUN apt-get update \
 && apt-get install -y --no-install-recommends tmux \
 && rm -rf /var/lib/apt/lists/*

# Claude Code (native installer) for the non-root user; lands in ~/.local/bin.
USER vscode
RUN curl -fsSL https://claude.ai/install.sh | bash
ENV PATH="/home/vscode/.local/bin:${PATH}"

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
