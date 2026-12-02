# 0020. The fake can lose webhooks

Status: accepted
Date: 2026-12-01

## Context

Webhook delivery is not guaranteed, and a real run with no public tunnel gets no webhooks, so only the poll of [0015](0015-the-poll-of-stuck-generations.md) settles generations. The fake of [0009](0009-a-fake-pixelforge-driver-behind-the-client-interface.md) needs a way to show both cases.

## Decision

- `[lost]` is a fake-only prompt keyword: no webhook event of that generation is delivered, `[reorder]` resends included.
- `PIXELFORGE_FAKE_WEBHOOKS` (`services.pixelforge.fake.webhooks`, default `true`) is a fake-only switch. With `false`, no webhook is delivered for any generation.
- Neither changes the fake's lifecycle: statuses, timing and usage follow the docs, and `GET /v1/generations/{id}` reads them.
- Delivery retries and random duplicates follow the docs and are not fake-only.

Rejected options:

- Lose events only at random: a run cannot choose which generation.
- An empty `PIXELFORGE_WEBHOOK_SECRET`: the route answers 500, a failed delivery rather than a missing one.

## Consequences

- A run or test on the fake can settle a generation through `pixelforge:poll` only.
- The fake-only keywords are `[reorder]` and `[lost]`. A new fake-only behaviour needs an ADR.
