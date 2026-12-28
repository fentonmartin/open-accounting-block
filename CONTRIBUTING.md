# Contributing

Thank you for helping improve this project. Bug reports, documentation, tests and code are all welcome.

## Ground rules

- **English only** in code, comments, docs, prompts and site text.
- **No runtime dependencies and no build step** for the tools. The docs build is one script with no packages.
- **No network calls** from the tools or the docs site, no analytics, no third-party scripts.
- **Synthetic data only.** Never commit a real ledger, a real bank statement, names of customers, or secrets. Replace names and amounts before you share a file in an issue.
- **Tests must pass** before you open a pull request.
- **A change to a posting rule starts with a conformance fixture**, then the code.

## Getting started

```
git clone https://github.com/fentonmartin/open-accounting-block.git
cd open-accounting-block
npm test
npm run serve:docs   # then open http://localhost:8080
```

## Workflow

1. Open an issue first for larger changes, so the approach can be agreed.
2. Create a branch from `main`.
3. Make the change and add or update tests.
4. If you changed `docs-src/`, `spec/features.json` or `ai/`, run `npm run build:docs` and commit the generated files with the change.
5. Run `npm test`.
6. Open a pull request. Describe what changed and why.

## Commit messages

Short, imperative English: `fix: reject a reversal of a reversal`. Prefixes: `feat`, `fix`, `docs`, `test`, `chore`, `ci`, `style`. One change per commit.

## Adding or changing a prompt

A prompt is one file in `ai/prompts/` with front matter (`title`, `use`, `needs`) and a body. It must assume the agent contract, and say so in its first line. If it relaxes a rule of the contract, it says which rule and why. Rebuild the docs.

## Reporting security issues

Do not open a public issue. See [SECURITY.md](SECURITY.md).

## License

By contributing, you agree that your contribution is licensed under the MIT License.
