---
title: Convert another system's export
use: You are moving into open-accounting-block.
needs: The export of the old system (CSV, XLSX text, or JSON) and, if you have it, a sample row for each file.
---
Follow the agent contract.

Convert the attached export from [name of the old system] into an open-accounting-block exchange document, version 1.

Steps:
1. Map the old chart of accounts to "accounts". Keep the old code in "code". Set the type from the old account class. Set "posting": false for group accounts. Show me the mapping table before the JSON.
2. Convert the transactions to "journals". For this task only, rule 1 of the contract is relaxed: you may write status "posted" for entries that are final in the old system, because I will compare the trial balances before importing. Use "draft" for everything uncertain.
3. key = "import:[old system]:[old entry id]:1". Never reuse a key.
4. Dates as YYYY-MM-DD. Amounts as decimal strings, no thousands separators.
5. If an entry does not balance in the old data, do not fix it. Leave it out and list it.

If the file is large, work in batches of [number] entries and say where you stopped. After the JSON, give me: entries converted, entries skipped and why, and the old system's trial balance next to the new one, so I can see whether they agree. Then tell me to run: node cli/oab.mjs validate [file].
