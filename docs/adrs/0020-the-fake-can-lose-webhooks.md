# 0020. The fake can lose webhooks

Status: accepted
Date: 2026-12-01

## Context

[0009](0009-a-fake-pixelforge-driver-behind-the-client-interface.md) makes `[reorder]` the one keyword that exists only in the fake. The Pixelforge docs say that webhook delivery is at least once and not guaranteed. A run on the real API with no public tunnel gets no webhook at all, and only the poll of [0015](0015-the-poll-of-stuck-generations.md) settles each generation. A run on the fake had no way to show either case.

## Decision

- `[lost]` is a second keyword that exists only in the fake. No webhook event of a `[lost]` generation is delivered, the `[reorder]` resend included.
- `PIXELFORGE_FAKE_WEBHOOKS` (`services.pixelforge.fake.webhooks`, default `true`) is a switch of the fake only. With `false`, the fake delivers no webhook event for any generation.
- Neither changes the lifecycle of the fake: the statuses, the timing and the usage stay as the docs say, and `GET /v1/generations/{id}` reads them.
- The retries and the random duplicates of a delivery follow the docs and are not fake-only behaviour.

Rejected options:

- A lost event only at random: a run cannot pick the generation whose webhooks are lost.
- `PIXELFORGE_WEBHOOK_SECRET` left empty to stop the webhooks: the route answers 500 to each event, which is a failed delivery, not a missing one.

## Consequences

- A run on the fake, and a test, can settle a generation through `pixelforge:poll` only.
- The fake-only keywords are `[reorder]` and `[lost]`. A new fake-only behaviour needs an ADR.
