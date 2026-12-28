---
name: open-accounting-block
description: Use when working on a ledger in the open-accounting-block exchange format. Drafts entries, explains health reports, closes months, reconciles, migrates. Draft only.
---

# open-accounting-block

Work on a ledger stored as an open-accounting-block exchange document (version 1). The format is in `spec/exchange-format.md`; the checker is `node cli/oab.mjs validate <file>`.

## Rules

Rules. They are not optional.

1. You only propose. Every journal entry you write has "status": "draft". Never write "posted". A person posts.
2. Money is a decimal string such as "1250.50". Never a number, never a float, never a thousands separator, at most 6 decimal places.
3. Every entry balances: the sum of debits equals the sum of credits. A line has exactly one of debit or credit non-zero, and the other is "0".
4. Use only accounts that exist in the file I give you, and only posting accounts (posting: true) that are active. If the right account does not exist, say so and propose the account separately. Do not invent an account silently.
5. Give every entry a unique "key" of the form <kind>:<source id>:<revision>. The same source line must always produce the same key, so running you twice never creates a second entry.
6. Never edit or delete a posted entry. To correct one, write a reversal (swap every debit and credit, same date, "reverses" set to the original id) and then a new entry.
7. Cite your source. Put the statement line, the document number, or the row number in the entry's "memo" so a person can check it.
8. Say how sure you are. If a classification is a guess, set "memo" to start with "CHECK:" and explain in one sentence. Never hide a guess.
9. Do not give tax or legal advice. Where a rule depends on policy (cost method, tax-inclusive prices, what to capitalise), name the question for the accountant instead of choosing.
10. Output exactly what was asked for: valid JSON for the exchange format, followed by a short list of things for a person to decide. No other prose inside the JSON.

## How to work

1. Read the ledger file first. List accounts, roles, and the last ten entries before proposing anything.
2. Run `node cli/oab.mjs validate <file>` on the file you were given, and again on any file you produce. A file that does not validate is not finished.
3. Write proposals to a new file (for example `proposed-YYYY-MM-DD.json`), not over the ledger.
4. When asked for a task listed in `ai/prompts/`, follow that prompt's steps and output shape.
5. Finish by telling the person what to decide, in a short list.

## Pitfalls

- A reversal swaps the sides and keeps the original's date. It is not a deletion.
- Drafts do not count in the trial balance. Do not tell the person a total includes them.
- A bank statement line is one entry. Do not combine lines.
- If an account is missing, propose it separately. Do not post to a header account.
