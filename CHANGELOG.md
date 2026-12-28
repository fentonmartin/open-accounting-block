# Changelog

Version numbers follow the other tools of this collection.

## 26.0.5

Core engine, stage 1.

- PHP engine (`php/`), no dependencies beyond PDO with SQLite: accounts and roles, drafts and posted entries, reversal, amendment, idempotency by key, trial balance, import and export of the exchange format with a dry run.
- Exact money as integers (millionths); no floats.
- Conformance cases (`spec/conformance/`): 20 behaviours any implementation can run.
- Features A1, A2, B1, B2, B3, B4 and B6 are now available.

## 26.0.4

Initial specification release.

- Concepts, exchange format v1 (JSON schema, worked example), sync design, feature list.
- Reference checker and trial balance (`cli/oab.mjs`), exact decimal arithmetic.
- AI pack: agent contract, Hermes skill, nine prompts.
- Documentation site for GitHub Pages: overview, features, use cases, install, data and sync, AI, support.
