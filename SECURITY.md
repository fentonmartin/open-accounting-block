# Security policy

## Supported versions

The `main` branch is the supported version.

## Reporting a vulnerability

Please do not report security issues in public issues or pull requests.

Report privately through GitHub: **Security, Report a vulnerability** on this repository. You will receive a response as soon as possible.

Include the steps to reproduce, the affected file or behaviour, and the expected impact.

## What is in scope

- A crafted exchange file that makes the checker run code, read local files, hang, or accept an unbalanced entry as valid.
- A way to make the documentation site load a script or contact another origin.
- A prompt or skill file in `ai/` that instructs an assistant to post entries, hide a guess, or send ledger data elsewhere.
- Secrets or personal data committed to the repository.

## What is not a vulnerability

The checker verifies structure and arithmetic. It does not prove that a ledger is correct, complete or honest, and it is not an audit. An assistant can still make a wrong draft; that is why a person posts. This is documented on the site.
