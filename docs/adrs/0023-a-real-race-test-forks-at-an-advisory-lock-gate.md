# 0023. A real-race test forks at an advisory-lock gate

Status: accepted
Date: 2026-12-01

## Context

Some rules hold only under concurrency. The submit locks the user row so that parallel submits cannot spend more than the balance ([0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md)). A test that sends the submits one after the other passes with no lock at all. The feature tests run in one PHP process, and `RefreshDatabase` keeps each test in one open transaction that no other connection can see. The tests must not sleep (ASGN-55).

## Decision

- A test of a race runs the racers as real processes. The parent forks children with `pcntl_fork`. Each child opens its own database connection and goes through the real path: the HTTP kernel, the controller and the transaction.
- A Postgres advisory lock is the start gate. The parent takes the lock before the fork. Each child waits on it with a shared lock. The parent reads `pg_locks` until every child waits there, then releases the lock, and the children start together. No child or parent sleeps.
- A child reports its outcome by its exit code. It ends by `pcntl_exec`, with no PHP shutdown. A PHP destructor would close the connections that the child shares with the parent, and that would end the gate early.
- The parent asserts the exit codes and the committed rows: the count of each row and the sum of each amount.
- A race test does not use `RefreshDatabase`. It commits its data, so the children see it, and it truncates the tables before and after each test. `tests/Pest.php` lists each race test and leaves it out of the `RefreshDatabase` binding of `Feature`.

Rejected options:

- Sequential requests in one process: they pass with no row lock, so the test proves nothing.
- A start at a time or after a sleep: slow, and on a loaded runner the children do not overlap.
- A separate script or test runner: a second command for CI, and the children would not share the fakes of the test (`Http::fake`, `Queue::fake`).

## Consequences

- The PHP of the devcontainer and of CI has the `pcntl` and `posix` extensions.
- A race test is in `RACE_TESTS` of `tests/Pest.php`. A race test that is not listed runs in a transaction, and its children wait for data they cannot see.
- A child inherits the fakes of the parent, so a child sends no HTTP call and pushes no job to a real queue.
- A race test that fails can leave committed rows; its truncation at the start of the next run removes them.

## Related

- [0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md): the row lock of the submit that the first race test checks.
- [0017](0017-browser-tests-run-in-process-and-drive-the-queue-and-the-clock.md): the other suite that drives time with no sleep.
