# 0017. Browser tests run in-process and drive the queue and the clock

Status: accepted
Date: 2026-12-01

## Context

A generation moves through its statuses in the background: the submit is a queued job ([0008](0008-pixelforge-errors-retries-and-limits.md)), and the fake moves it to processing 1–3 s after create and to its end 5–30 s later, by delayed jobs that send webhooks through the HTTP kernel ([0009](0009-a-fake-pixelforge-driver-behind-the-client-interface.md)). History shows each status by a 2 s poll ([0010](0010-live-status-by-inertia-polling.md)). The Pest browser plugin (`pestphp/pest-plugin-browser`, Playwright's Chromium) serves the app from the test's PHP process, answers only while the test waits in a page call, and starts no worker.

## Decision

- Browser tests use the Pest browser plugin, in the `Browser` suite of `phpunit.xml`, with `RefreshDatabase`. `composer test` runs them, so CI does.
- The test is the worker. The queue is `database`. A helper moves the clock, checks that a job is due, and runs `queue:work --once` in-process.
- The test moves the clock with `travelTo` past each fake delay: create plus 3 s for processing, plus 33 s for the end. The clock starts frozen at real time, since the browser keeps its real clock and a cookie set in the past expires at once.
- No sleep. Page assertions wait, with the plugin's timeout, for the poll to show the status.
- Webhooks reach the app as the fake sends them. A test does not call the webhook service directly.
- The fake keeps its delays; tests do not configure them.

Rejected options:

- A separate `queue:work` process: `travelTo` cannot move its clock, and it cannot see rows in the test's open `RefreshDatabase` transaction.
- The `sync` queue: delayed jobs run inside the submit request, so the page never shows queued or processing.
- Real waits: slow and flaky on CI.
- Configurable fake delays: a test-only setting, and the documented delays go untested.

## Consequences

- CI installs Playwright's Chromium with its system dependencies before `composer ci:check`. `composer run setup` installs it in a worktree.
- Job order is fixed by the test, so it is repeatable. A job that is not due fails the test at the helper.
- A change to the fake's delays changes the clock moves of the browser tests.
