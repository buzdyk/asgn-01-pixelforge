# 0003. Each worktree has its own databases

Status: accepted
Date: 2026-12-01

## Context

All checkouts (the primary one and each `.worktrees/<name>`) share one Postgres service. A shared database lets a migration on one branch change every checkout, and parallel test runs break each other through `RefreshDatabase`. Postgres limits a database name to 63 bytes.

## Decision

Each worktree has a dev database `pixelforge_<n>` and a test database `pixelforge_<n>_test`. The primary checkout keeps `pixelforge` and `pixelforge_testing`.

- `<n>` is the worktree name lowercased, with each byte outside `[a-z0-9_]` replaced by `_`. Over 47 bytes, it is cut to 38 bytes plus `_` and 8 hex digits of the POSIX `cksum` of the name. `worktree_db` in `scripts/worktree-lib.sh` is the one place that computes it.
- The checkout's `.env` holds both names (`DB_DATABASE`, `DB_TEST_DATABASE`). Nothing else sets `DB_DATABASE`. The test bootstrap sets the test database before Laravel boots, and stops if it equals the dev database.
- `make worktree` creates the databases and `make worktree-remove` drops them. `make worktree` also drops each `pixelforge_*` database that no worktree under `.worktrees/` (per `git worktree list`) claims.

Rejected options:

- Fail on a long name: it would block creating a worktree from a long branch name.
- One database with a schema per worktree: `RefreshDatabase` and `migrate:fresh` work on a whole database.

## Consequences

- Any `pixelforge_*` database other than `pixelforge` and `pixelforge_testing` belongs to a worktree. Do not create one by hand: the sweep drops it.
- One Postgres service serves one clone. Two clones on one service drop each other's worktree databases.
- A worktree name is refused if its databases would equal `pixelforge_testing` or another worktree's, if it nests in or around another worktree, or if it is not a plain relative path (leading or trailing `/`, or an empty, `.` or `..` part).
- Code that needs a worktree's database name calls `worktree_db` or follows the rule exactly.
