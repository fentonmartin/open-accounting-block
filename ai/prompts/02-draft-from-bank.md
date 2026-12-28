---
title: Draft entries from a bank statement
use: You have a bank statement and want entries to review.
needs: The ledger file (exchange format) and the bank statement as CSV or pasted text.
---
Follow the agent contract.

I attach my ledger file and a bank statement for [bank account name] covering [period]. The ledger account for this bank account is [account code].

For each statement line, propose one draft journal entry:
- money in: debit the bank account, credit the account that best explains it (revenue, receivable, owner capital, interest income...);
- money out: credit the bank account, debit the account that best explains it (an expense, a payable, an asset...).

Rules for this task:
- key = "bank:[bank account code]:[statement date]-[line number]:1".
- memo = the statement description, then " | line [n]".
- Use the account names and past entries in my ledger as hints for classification. If a past entry with a similar description exists, use the same account and say so.
- If a line could be two things, pick the more likely, start the memo with "CHECK:" and say what the other option is.
- Do not guess invoice numbers. Do not combine lines.

Return only a "journals" array that I can merge into my file. After it, list every line you marked CHECK and every line you could not classify, with a one-sentence reason each. Finish with the total money in, the total money out, and the net change, so I can compare it with the statement's closing balance.
