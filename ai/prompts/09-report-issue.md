---
title: Prepare an issue report
use: Something is wrong and you want to report it well.
needs: What happened, and a small sample of the data.
---
Help me write a bug report for the open-accounting-block repository. Do not include any real names, amounts, bank details, tax numbers or addresses.

What I was doing: [describe]
What I expected: [describe]
What happened: [describe]
Version: [vX.Y.Z from the page footer or package.json]
Where it runs: [local, shared hosting, container; operating system]

Do this:
1. Ask me one question at a time until you know enough to reproduce it.
2. Reduce my data to the smallest exchange-format file that still shows the problem. Replace every real name and amount with made-up ones. Keep account structure and the shape of the entries.
3. Run the reference checker mentally and tell me what it should print; I will run: node cli/oab.mjs validate [file], and tell you the real output.
4. Write the report with these headings: Summary, Steps to reproduce, Expected, Actual, Version and environment, Minimal file (in a code block).
5. Tell me which label fits: bug, data or migration problem, feature request. If it is a security problem, tell me to use the private security report instead of a public issue.
