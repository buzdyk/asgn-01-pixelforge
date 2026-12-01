# 0019. Frontend unit tests run on the Vitest of Vite+

Status: accepted
Date: 2026-12-01

## Context

The frontend has logic with timing rules of its own, such as the debounce, the cancel and the check that drops the answer of an older request in `useEstimate`. The Pest browser tests (ADR [0017](0017-browser-tests-run-in-process-and-drive-the-queue-and-the-clock.md)) drive whole pages through the server and cannot place an answer of the server inside a 300 ms window. Vite+ is the lint, format and build toolchain of the frontend, and it bundles Vitest.

## Decision

- Frontend unit tests run on the Vitest that Vite+ bundles: `pnpm test` runs `vp test run`, one run with no watch. A test imports the Vitest API from `vite-plus/test`. The repo has no `vitest` dependency of its own.
- The settings are the `test` block of `vite.config.ts`. There is no `vitest.config.ts`.
- A test file sits next to the file that it tests and is named `<name>.test.ts`, under `resources/js/`.
- The DOM is `happy-dom`. A composable that needs a component instance (a lifecycle hook) runs in a small host component that the test mounts with `createApp`.
- A test makes no HTTP request. It mocks `useHttp` of `@inertiajs/vue3` with a fake whose requests the test answers by hand, and it mocks each Wayfinder action that the code under test imports, so the test does not depend on the generated files.
- A test controls time with the fake timers of Vitest (`vi.useFakeTimers()`). No sleep and no real wait.
- `scripts/ci-check` runs `pnpm test`, so `composer ci:check` and CI run it.

Rejected options:

- A `vitest` devDependency beside Vite+: a second Vitest whose version can drift from the one the toolchain pins.
- `jsdom`: heavier and slower to start, with no feature these tests need.
- `@vue/test-utils`: a dependency for a mount that `createApp` does in a few lines, while component tests are out of scope.
- The generated Wayfinder files in tests: a test run would need `pnpm build` first.

## Consequences

- A change that breaks a timing rule of a composable with a unit test fails `pnpm test` before a browser test runs.
- An upgrade of `vite-plus` can change the Vitest version, and with it the API of the tests.
- A test of a component or a page needs its own decision on the mount library.
- A new composable that calls the server mocks `useHttp` and its actions the same way.

## Related

- [0017](0017-browser-tests-run-in-process-and-drive-the-queue-and-the-clock.md): the browser tests, which stay the test of whole pages.
