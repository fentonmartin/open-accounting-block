---
title: Reconcile a bank account
use: You want to match a statement against the books.
needs: The ledger file and the bank statement.
---
Follow the agent contract.

Match each line of the attached bank statement for [bank account code], [period], against the posted entries that touch that account in the ledger.

Return three lists:
1. Matched: statement line and entry id, with the reason (same amount and date, or amount and a clear description).
2. On the statement, not in the books: propose a draft entry for each, with key "bank:[code]:[date]-[line]:1".
3. In the books, not on the statement: entry id, date, memo, amount, and the likely cause (timing, a duplicate, a wrong account).

Never match two lines to one entry, or one line to two. Finish with: statement closing balance, book balance on the same date, the difference, and which of lists 2 and 3 explain it. If they do not explain the whole difference, say how much is left.
