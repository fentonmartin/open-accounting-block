# Sync

How a host application (a point of sale, a billing tool, a store) and open-accounting-block keep one ledger, in either direction, without a shared database.

Status: built in the PHP engine (`php/src/Sync.php`, `Ledger::sync()`), proven by the `sync-*` conformance cases. The HTTP handler is `php/public/sync.php`.

## Why this is simpler than usual sync

Posted entries are immutable and corrected only by new entries ([concepts.md](concepts.md) section 5). So the ledger is **append-only**, and append-only data does not conflict: two sides either have an entry or they do not. The only data that can disagree is small: accounts, settings, and drafts.

## The contract

Both sides expose the same four operations. Over HTTP they are plain JSON; locally they can be file exchange of the format in [exchange-format.md](exchange-format.md).

| Operation | Does |
|---|---|
| `changes(since)` | Returns accounts and journals created or changed after a cursor, plus the next cursor |
| `apply(batch)` | Applies a batch of the same shape and returns, per item, `created`, `unchanged`, `replaced` or `rejected` with a reason |
| `snapshot()` | Returns the whole ledger as an exchange document |
| `health()` | Returns the checker's summary, so a sync can refuse to continue on a broken ledger |

## Rules

1. **Journals are matched by `key`.** An entry that already exists is `unchanged`. Nothing is overwritten.
2. **Posted never changes.** A correction arrives as a new entry (a reversal, or an amendment that links both). A difference in a posted entry with the same key is a conflict that stops the sync and is reported, never merged.
3. **Drafts are replaced by key.** The newer `updated_at` wins; on a tie the entry from the document's owner (the host) wins.
4. **Accounts are matched by `id`.** Name, code, parent and active flag take the newer `updated_at`; ties go to the host. `type` and `role` assignments follow the rules in concepts section 3. A type change on an account that has postings is rejected.
5. **Order does not matter.** A journal that mentions an account not yet received waits in a pending list until the account arrives.
6. **Every side keeps `origin`.** An entry is never sent back to the side it came from.
7. **Failure is safe.** `apply` is atomic per entry. An interrupted sync resumes from the last cursor and repeats nothing, because of rule 1.
8. **A dry run comes first.** `apply` with `dry_run: true` returns what would happen and changes nothing.

## What stays on the host

The host owns its documents (a sale, a purchase, a payment) and the posting rules that turn them into entries. The engine owns the ledger. The host sends entries it has produced; it never sends documents. Reports, the checker and the AI tools read the ledger only.

## Proving two sides agree

Both sides run the same conformance fixtures. For each fixture, a source document goes in and the exact entries (accounts by role, amounts, keys) must come out, byte for byte, on every side. A change to a posting rule changes the fixture first. This is how two codebases stay one behaviour.

## Not in scope

No two-way sync of host documents. No merging of posted entries. No sync of attachments in the first release.

## The PHP engine

```php
$feed = $host->sync()->changes($cursor, 'engine');            // entries after the cursor, minus those the engine sent
$report = $engine->sync()->apply(['origin' => 'host'] + $feed); // created, unchanged, replaced, pending, conflict, skipped
```

- The cursor is the sequence number of the last entry scanned, as a string. It only grows. `limit` cuts a batch short; ask again with the returned cursor.
- `origin` is the sender's name. It is stored on each entry it creates, and `changes(since, for)` leaves out entries whose origin is `for`.
- A posted entry that differs under the same key is reported as `conflict`; the batch stops there and the rest is `skipped`. Entries before it stay.
- An entry whose account, or whose reversed entry, has not arrived is `pending`. It is kept and retried at the start of every later `apply`.
- `dry_run` returns the same report and writes nothing.
- The handler answers 403 until the environment variable `OAB_SYNC_SECRET` is set, and then only to requests with the same value in the `X-Sync-Secret` header.
