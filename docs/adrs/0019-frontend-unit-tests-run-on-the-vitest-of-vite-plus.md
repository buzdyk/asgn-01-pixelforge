# 0019. Frontend unit tests run on the Vitest of Vite+

Status: accepted
Date: 2026-12-01

## Context

Some frontend logic has its own timing rules, such as the debounce, cancel and stale-answer check in `useEstimate`. The browser tests ([0017](0017-browser-tests-run-in-process-and-drive-the-queue-and-the-clock.md)) cannot place a server answer inside a 300 ms window. Vite+ is the frontend toolchain and bundles Vitest.

## Decision

- Tests run on the Vitest bundled with Vite+: `pnpm test` runs `vp test run`. Tests import from `vite-plus/test`. No separate `vitest` dependency.
- Settings live in the `test` block of `vite.config.ts`; no `vitest.config.ts`.
- A test sits next to its file as `<name>.test.ts` under `resources/js/`.
- DOM is `happy-dom`. A composable that needs a component instance runs in a small host component mounted with `createApp`.
- No HTTP. Tests mock `useHttp` of `@inertiajs/vue3` with a fake answered by hand, and mock each imported Wayfinder action, so they do not depend on generated files.
- Time is controlled with `vi.useFakeTimers()`. No sleeps.
- `scripts/ci-check` runs `pnpm test`, so CI does.

Rejected options:

- A separate `vitest` devDependency: its version can drift from the toolchain's.
- `jsdom`: heavier, with nothing these tests need.
- `@vue/test-utils`: a dependency for what `createApp` does in a few lines.

## Consequences

- A `vite-plus` upgrade can change the Vitest version and its API.
- Component or page tests need their own decision on a mount library.
- A new composable that calls the server mocks `useHttp` and its actions the same way.
