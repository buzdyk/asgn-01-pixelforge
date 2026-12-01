# 0017. Browser tests run in-process and drive the queue and the clock

Status: accepted
Date: 2026-12-01

## Context

A generation moves through its statuses in the background. The submit is a queued job (ADR 0008). The fake driver moves each generation to processing 1–3 s after the create, and to its end 5–30 s after that (ASGN-78), by delayed jobs that send each webhook through the HTTP kernel (ADR 0009). The History page shows each status by a 2 s poll (ADR 0010). A browser test of this lifecycle needs a worker to run the jobs and needs time to pass for the delays.

The Pest browser plugin (`pestphp/pest-plugin-browser`) drives the Chromium of Playwright. It serves the app from an HTTP server in the PHP process of the test, and it starts no queue worker. The server answers the browser only while the test waits in a call of the page, such as an assertion.

## Decision

- Browser tests use the Pest browser plugin, in the `Browser` suite of `phpunit.xml`, with `RefreshDatabase`. They run in `composer test`, so CI runs them.
- The test is the worker. The browser tests set the queue to `database`. A helper moves the clock to a given time, checks that a job is due, and runs `queue:work --once` in the test's process.
- The test moves the clock with `travelTo` past each delay of the fake: to the create plus 3 s for processing, to the create plus 33 s for the end. The clock starts frozen at the real time, since the browser keeps its real clock and a session cookie set at a past time expires at once.
- No sleep. An assertion of the page waits, with the timeout of the plugin, for the poll of the page to show the status.
- Each webhook reaches the app as the fake sends it: through the HTTP kernel, the signature middleware and the controller. A test does not call the webhook service directly.
- The fake keeps its delays. A test does not configure them.

Rejected options:

- A separate worker process (`queue:work` beside the test): it has its own clock, so `travelTo` cannot move it past the delays. It also cannot see the rows that `RefreshDatabase` keeps in the open transaction of the test.
- The `sync` queue: the delayed jobs of the fake run at once, inside the request of the submit, and the page never shows queued or processing.
- Real waits (`sleep`, or a test that waits out the delays): slow, and flaky on a loaded CI runner.
- Configurable delays in the fake: a test-only setting in the driver, and the delays of the docs would go untested.

## Consequences

- CI installs the Chromium of Playwright with its system dependencies before `composer ci:check`. `composer run setup` installs Chromium in a worktree.
- A browser test runs each job at a time that it chooses, so the order of the statuses is fixed and the test is repeatable.
- A test that needs a job to run calls the helper. A job that is not due at that time fails the test at the helper, not later in the page.
- A change to the delays of the fake changes the clock moves of the browser tests.

## Related

- [0008](0008-pixelforge-errors-retries-and-limits.md): the submit is a queued job.
- [0009](0009-a-fake-pixelforge-driver-behind-the-client-interface.md): the fake driver and its webhooks through the HTTP kernel.
- [0010](0010-live-status-by-inertia-polling.md): the 2 s poll of the History page.
