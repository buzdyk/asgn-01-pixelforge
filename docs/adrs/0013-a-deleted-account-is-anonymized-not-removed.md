# 0013. A deleted account is anonymized, not removed

Status: accepted
Date: 2026-12-01

## Context

Generations and charges reference their user with a `restrictOnDelete` foreign key. The admin report sums charges per user to match Pixelforge's `GET /v1/usage`. Removing a user row either fails at the key or, with a cascade, removes the charges. A generation can still be pending when its user deletes the account ([0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md)).

## Decision

- A deleted account is anonymized; the user row is never removed.
- Anonymization replaces the name and email with placeholders and the password with an unknown one, and removes the two-factor secrets, remember token, passkeys, sessions and password reset tokens. The placeholder email holds the user ID, so the old email is free to sign up again.
- `users.anonymized_at` marks the row. It is set once in the same transaction and never cleared.
- Every account takes this path, even one with no history.

Rejected options:

- Hard delete with a cascade: removes charges the report and ledger need.
- `SoftDeletes`: the email stays taken, and history queries must include trashed rows.
- Hard delete when there is no history: the check races with a submit.

## Consequences

- The app never deletes a user row.
- A pending generation of an anonymized user settles as usual.
- Code that lists or counts active users filters on `anonymized_at IS NULL`.
- An anonymized account cannot be restored; signing up with the old email makes a new user.
- A remaining credit balance stays on the row. A refund or forfeit is a separate decision.
