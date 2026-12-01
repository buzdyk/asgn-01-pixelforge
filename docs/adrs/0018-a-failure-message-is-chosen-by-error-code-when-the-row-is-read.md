# 0018. A failure message is chosen by error code when the row is read

Status: accepted
Date: 2026-12-01

## Context

A failed or rejected generation stores `error_code` and `error_message`. For a failed row, `error_message` is the text of Pixelforge, as the webhook or the poll gave it. For a rejected row, it is the text the submit job chose. The provider text can change, can name a cause we cannot confirm, and can say "You were not charged" in words that are not ours ([0005](0005-what-the-user-pays.md)). Rows written before a change of our texts keep the old text.

## Decision

- The message a user reads for a failed or rejected row is chosen from its status and its `error_code`, by one map (`App\Pixelforge\FailureMessage`), each time the row is read. It is never the text of the provider.
- One exception: a `rejected` row with `validation_failed` shows its stored `error_message`, the field error of the request we sent. With no stored text it shows the generic message.
- An unknown code, a code of the other terminal status, or no code gets the generic message: "Something went wrong on our side."
- "You were not charged." is a separate note next to each message, not part of a message.
- `error_message` stays a record for us: the provider text of a failed row, and the text the submit job stored for a rejected row. The submit job stores the message of the same map.

Rejected options:

- Show the stored `error_message`: the provider text reaches the user, and old rows keep old wording.
- Rewrite old rows in a migration: a new code or a new text needs another migration.

## Consequences

- A change of a message changes it for old rows too, with no migration.
- A new error code of Pixelforge shows the generic message until the map gets a case for it.
- A page shows a failure through the `failure` field of the resource, not through `error_message` or `error_code`.
