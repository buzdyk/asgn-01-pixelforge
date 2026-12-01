# 0010. Live status by Inertia polling, not broadcasting

Status: accepted
Date: 2026-12-01

## Context

The history page (ASGN-26) lists the generations of a user with a status badge. The badge must update without a page reload while a generation is in flight. An image takes 5 to 90 s at Pixelforge. The status changes only on the server, through the sync service of ADR 0007. The page needs a way to get each change, and a way to say so when it cannot.

The statuses that the page shows:

- In flight: waiting (the `pending` of ADR 0007), queued and processing.
- Terminal: succeeded, failed and rejected. A terminal status never changes (ADR 0007).

## Decision

The page polls the server with Inertia's `usePoll` and reloads only the `generations` prop ([Inertia docs: polling](https://inertiajs.com/docs/v3/data-props/polling.md)).

- The page calls `usePoll(2000, { only: ['generations'] }, { autoStart: false, mode: 'rest' })` from `@inertiajs/vue3` (Inertia 3).
- The page calls `start()` while any generation in the prop is not terminal, and `stop()` once all are terminal. A page with only terminal generations does not poll.
- `mode: 'rest'` waits for the response before it waits for the next tick, so slow requests do not pile up.
- The page keeps the default `background: 'throttle'`, so a hidden tab polls less often.
- The server is the only source of the status. The browser never sets or guesses a status, and it never moves one on by a timer. It only shows what the last good response sent, under the forward-only rule of ADR 0007.
- A failed poll calls `onHttpException` or `onNetworkError` ([Inertia docs: manual visits](https://inertiajs.com/docs/v3/the-basics/manual-visits.md)). Both go in the second argument of `usePoll`, next to `only`, and both return `false`, so Inertia shows no error modal. Then the page shows a "Status not current" notice with the time of the last good update. It does not show the old badges as live. The poll keeps running, and the next good response clears the notice.

Rejected options:

- Reverb or Echo (push over a websocket): it needs a websocket server in dev, in CI and on Laravel Cloud (ADR 0001). A delay of a few seconds is fine for an image that takes 5 to 90 s.
- Polling all the time: a page with only terminal generations would load the server for no change.
- `mode: 'interval'` (a tick every 2 s, whether or not the last response came back): slow responses pile up.

## Consequences

- Each poll is one authorized GET of the page with a partial reload of `generations`. The page's controller must stay cheap: one paginated query, plus at most one cache read of the price list when a row shows the cost of "Try again" (`PricingCatalog::cached()`, ADR 0006). A poll never calls Pixelforge.
- The page must tell the terminal statuses apart from the in-flight ones, to know when to start and stop the poll.
- A status reaches the page up to 2 s plus the time of one request after the server writes it, and later in a hidden tab.
- A failed poll never shows an old status as live, and the page recovers by itself on the next good response.

## Related

- [0001](0001-the-stack-and-the-deploy-target.md): Inertia 3 and the Laravel Cloud deploy.
- [0007](0007-sync-with-pixelforge-one-snapshot-service-and-forward-only-status.md): the statuses, the forward-only rule and the one writer of a status.
