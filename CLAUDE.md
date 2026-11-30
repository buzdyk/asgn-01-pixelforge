# Agent notes

## Linear and GitHub

This repo runs in a devcontainer where `LINEAR_API_KEY` and `GH_TOKEN` are already set in the environment.

- **Linear:** use the `linear` CLI (`linear --help`), not a Linear MCP connector. A missing or "not connected" Linear MCP/connector is expected here; ignore it. The team is `ASGN` (Assignments).
  - Examples: `linear issue list`, `linear issue view ASGN-123`, `linear issue create`, `linear api '<graphql>'`.
- **GitHub:** use the `gh` CLI; it authenticates through `GH_TOKEN`.
