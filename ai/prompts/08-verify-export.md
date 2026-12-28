---
title: Verify an export before migrating
use: You are about to move the ledger somewhere else.
needs: The export file.
---
Follow the agent contract.

I am about to migrate this ledger. The attached file is the export.

Check it as a careful bookkeeper would, without changing anything:
- It declares format "open-accounting-block" and version 1.
- Every entry balances; every key and id is unique; every account an entry uses exists.
- No posted entry is on a header account.
- Every reversal mirrors the entry it reverses.
- The count of accounts, entries and lines, and the trial balance totals (debit, credit), so I can compare them after the import.

Then tell me, in a short list, what I should compare on the new system after importing: counts, the trial balance on [date], and the balance of [three accounts that matter to me]. If you find a problem, say exactly where (path in the JSON) and what it is. Remind me to run: node cli/oab.mjs validate [file].
