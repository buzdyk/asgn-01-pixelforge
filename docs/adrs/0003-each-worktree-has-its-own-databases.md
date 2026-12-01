# 0003. Each worktree has its own databases

Status: accepted
Date: 2026-12-01

## Context

All checkouts of the repo, the primary one and each `.worktrees/<name>`, share one Postgres service. When they share one dev database and one test database, a migration on one branch changes the database of every checkout, and two test runs at the same time break each other through `RefreshDatabase`. Postgres limits a database name to 63 bytes.

## Decision

Each worktree has its own dev database `pixelforge_<n>` and test database `pixelforge_<n>_test`. The primary checkout keeps `pixelforge` and `pixelforge_testing`.

- Name. `<n>` is the worktree name lowercased, with each byte outside `[a-z0-9_]` replaced by `_`. When `<n>` is over 47 bytes, so that the test name would pass 63, it is cut to 38 bytes and gets `_` and 8 hex digits of the POSIX `cksum` of the worktree name. The name stays readable, fits the limit and stays distinct for names with a common long prefix. `worktree_db` in `scripts/worktree-lib.sh` is the one place that computes it.
- Config. The `.env` of the checkout holds both names, as `DB_DATABASE` and `DB_TEST_DATABASE`. No container environment and no `phpunit.xml` entry sets `DB_DATABASE`. The test bootstrap sets the test database before Laravel boots, and stops when it equals the dev database.
- Lifetime. `make worktree` creates the databases. `make worktree-remove` drops them. `make worktree` also drops each `pixelforge_*` database that no worktree in `.worktrees/` claims (a worktree that `git worktree list` gives, named by its path under `.worktrees/`), so a worktree removed by other means loses its databases on the next `make worktree`.

Rejected options:

- Fail on a long name: a long branch-derived name would block the creation of a worktree.
- One shared database with a schema per worktree: Laravel and `RefreshDatabase` work on a database, and `migrate:fresh` drops every table of it.

## Consequences

- A `pixelforge_*` database that is not `pixelforge` or `pixelforge_testing` belongs to a worktree. Do not create one by hand for other uses: the sweep drops it.
- One Postgres service serves one clone of the repo. The sweep of a clone drops the `pixelforge_*` databases of each worktree that it does not have, so two clones on one service drop each other's worktree databases.
- A worktree name whose databases would equal `pixelforge_testing` or those of another worktree is refused, and so is a name that nests in or around another worktree, and a name that is not a plain relative path (a leading or trailing `/`, or an empty, `.` or `..` part): the sweep names a worktree by the path that git stores, so such a name would get databases that the same run drops.
- Code that needs the database name of a worktree calls `worktree_db`, or follows the rule above exactly.
