# 0013. A deleted account is anonymized, not removed

Status: accepted
Date: 2026-12-01

## Context

Each generation and each charge references its user with a `restrictOnDelete` foreign key (ASGN-16). The admin report sums the charges of each user and matches `GET /v1/usage` of Pixelforge. A user can delete the account from the settings. A removed user row either fails at the foreign key or, with a cascade, removes the charges that the report needs. A generation can still be pending when its user deletes the account, and it settles later ([0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md)).

## Decision

- A deleted account is anonymized. Its user row is never removed, so each generation, charge and ledger entry of the user stays as it was.
- Anonymization removes the personal data and each way to sign in: the name and the email are replaced with placeholders, the password with an unknown one, and the two-factor secrets, the remember token, the passkeys, the sessions and the password reset tokens are removed. The placeholder email holds the user ID, so the old email is free for a new sign-up.
- `users.anonymized_at` marks an anonymized row. It is set once, in the transaction that anonymizes the row, and is never cleared.
- Each account takes this path, also one with no generations and no charges.

Rejected options:

- A hard delete with a cascade: it removes the charges that the admin report and the ledger need.
- `SoftDeletes`: the email stays taken by the unique index, and each query of the history must include the trashed rows.
- A hard delete for a user with no history: a check before the delete races with a submit, and two paths need two sets of tests.
- No marker column: code that must tell an anonymized row apart has to match an email pattern.

## Consequences

- The `users` table only grows. A user row is never deleted by the app.
- A pending generation of an anonymized user settles on its row as usual. Nothing is cancelled.
- Code that lists or counts active users filters on `anonymized_at IS NULL`.
- An anonymized account cannot be restored. A new sign-up with the old email is a new user, with no history.
- A remaining credit balance stays on the anonymized row. A refund or a forfeit of it is a separate decision.

## Related

- [0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md): the ledger that references the user row.
