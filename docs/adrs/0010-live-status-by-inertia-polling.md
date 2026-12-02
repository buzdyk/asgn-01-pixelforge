# 0010. Live status by Inertia polling, not broadcasting

Status: accepted
Date: 2026-12-01

## Context

The history page shows a status badge per generation, which must update without a reload while a generation is in flight (5 to 90 s at Pixelforge). Status changes only on the server ([0007](0007-sync-with-pixelforge-one-snapshot-service-and-forward-only-status.md)). In flight: waiting (`pending`), queued, processing. Terminal: succeeded, failed, rejected.

## Decision

The page polls with Inertia's `usePoll` and reloads only the `generations` prop ([Inertia docs: polling](https://inertiajs.com/docs/v3/data-props/polling.md)).

- `usePoll(2000, { only: ['generations'] }, { autoStart: false, mode: 'rest' })` from `@inertiajs/vue3`.
- `start()` while any generation is in flight, `stop()` once all are terminal.
- `mode: 'rest'` waits for each response before the next tick, so slow requests do not pile up. The default `background: 'throttle'` stays.
- The browser never sets, guesses or advances a status; it shows the last good response.
- A failed poll is caught by `onHttpException` or `onNetworkError` ([Inertia docs: manual visits](https://inertiajs.com/docs/v3/the-basics/manual-visits.md)), both in the second argument and both returning `false` so no error modal shows. The page shows "Status not current" with the time of the last good update. The poll keeps running, and the next good response clears the notice.

Rejected options:

- Reverb or Echo over websockets: a websocket server in dev, CI and production, for an image that takes 5 to 90 s anyway.
- `mode: 'interval'`: slow responses pile up.

## Consequences

- Each poll is one authorized GET with a partial reload. The controller must stay cheap: one paginated query, plus at most one `PricingCatalog::cached()` read for the "Try again" cost ([0006](0006-the-price-list-of-the-estimate.md)). A poll never calls Pixelforge.
- A status reaches the page up to 2 s plus one request after the write, later in a hidden tab.

## Related

- [0001](0001-the-stack-and-the-deploy-target.md): Inertia 3 and the deploy.
