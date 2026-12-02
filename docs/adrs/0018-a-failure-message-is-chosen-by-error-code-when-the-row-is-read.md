# 0018. A failure message is chosen by error code when the row is read

Status: accepted
Date: 2026-12-01

## Context

A failed or rejected generation stores `error_code` and `error_message`. For a failed row, the message is Pixelforge's text; for a rejected row, the submit job's. Provider text can change, can name causes we cannot confirm, and can promise "not charged" in words that are not ours ([0005](0005-what-the-user-pays.md)). Old rows keep old text.

## Decision

- The message a user reads is chosen from the row's status and `error_code` by one map (`App\Pixelforge\FailureMessage`), each time the row is read. Never the provider's text.
- Exception: a `rejected` row with `validation_failed` shows its stored `error_message` (the field error of our request), or the generic message if empty.
- An unknown code, a code of the other terminal status, or no code gets the generic "Something went wrong on our side."
- "You were not charged." is a separate note next to the message.
- `error_message` stays a record for us. The submit job stores the map's message for rejected rows.

Rejected options:

- Show the stored `error_message`: provider text reaches the user, and old rows keep old wording.
- Rewrite old rows in a migration: every text change needs another migration.

## Consequences

- A message change applies to old rows too.
- A new Pixelforge error code shows the generic message until the map handles it.
- A page shows a failure through the resource's `failure` field, not `error_message` or `error_code`.
