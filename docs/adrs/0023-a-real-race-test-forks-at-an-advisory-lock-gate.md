# 0023. A real-race test forks at an advisory-lock gate

Status: accepted
Date: 2026-12-01

## Context

Some rules hold only under concurrency, such as the user row lock that stops parallel submits from overspending ([0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md)). Sequential submits pass with no lock. Feature tests run in one PHP process inside a `RefreshDatabase` transaction no other connection can see. Tests must not sleep.

## Decision

- Racers are real processes. The parent forks children with `pcntl_fork`; each opens its own connection and goes through the HTTP kernel, controller and transaction.
- A Postgres advisory lock is the start gate. The parent holds it before forking, each child waits on it with a shared lock, and the parent reads `pg_locks` until all children wait, then releases. No sleeps.
- A child reports by exit code and ends via `pcntl_exec`, skipping PHP shutdown, because a destructor would close connections shared with the parent and open the gate early.
- The parent asserts exit codes and committed rows: counts and sums.
- Race tests do not use `RefreshDatabase`. They commit data and truncate tables before and after each test. They are listed in `RACE_TESTS` in `tests/Pest.php`, which leaves them out of the `Feature` binding.

Rejected options:

- Sequential requests: pass with no lock, so prove nothing.
- Start at a time or after a sleep: slow, and children may not overlap on a loaded runner.
- A separate script or runner: a second CI command, and children would not share the test's fakes.

## Consequences

- PHP in the devcontainer and CI has `pcntl` and `posix`.
- An unlisted race test runs in a transaction, and its children wait for data they cannot see.
- Children inherit the parent's fakes, so they make no real HTTP calls or queue pushes.
- A failed race test can leave rows; the next run's truncation removes them.

## Related

- [0017](0017-browser-tests-run-in-process-and-drive-the-queue-and-the-clock.md): the other suite that drives time with no sleep.
