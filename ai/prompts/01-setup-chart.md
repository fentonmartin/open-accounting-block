---
title: Set up a chart of accounts
use: You are starting a new ledger for a business.
needs: Nothing. Describe the business below.
---
Follow the agent contract.

Create a starter chart of accounts for this business and return it as the "accounts" array of an open-accounting-block exchange document (version 1).

Business: [what it sells, how it is paid, whether it holds stock, whether it charges tax, country]
Currency: [for example IDR]

Requirements:
- Use five types only: asset, liability, equity, income, expense.
- Group accounts under header accounts (posting: false). Children keep their parent's type.
- Give these roles to exactly one account each, where they apply: cash, receivable, inventory, payable, tax_payable, equity, revenue, returns, shipping, cogs, expense.
- Use short, plain account names. Four-digit codes, grouped by type (1000 assets, 2000 liabilities, 3000 equity, 4000 income, 5000 expenses).
- Do not include journals. Return "journals": [].

After the JSON, list at most five questions for the owner or accountant that would change the chart (for example: do you want separate accounts for each bank?).
