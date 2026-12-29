# Agent tools (stdio)

`php/bin/oab-tools` lets an AI assistant read a ledger and propose entries. It speaks JSON-RPC 2.0 over stdio in the Model Context Protocol shape: one JSON message per line on stdin, one answer per line on stdout. Protocol version `2024-11-05`.

Start it with `OAB_TOOLS_DB=/path/to/ledger.sqlite php php/bin/oab-tools`. `OAB_TOOLS_COMPANY` binds it to one company (default: the default company). Without `OAB_TOOLS_DB` it exits with status 2.

## What it can and cannot do

Five tools. Four read. One, `propose_entry`, puts a suggestion in the approval queue (`Ledger::approvals()`), where it stays `pending` until a person approves it. **No tool posts, approves, rejects, reverses, amends, deletes or imports.** A name outside the list is a JSON-RPC error (`-32602`). The code never calls those engine methods, and `php/tests/tools.php` checks both.

## Messages

- `initialize` answers with `protocolVersion`, `capabilities: {tools: {}}`, `serverInfo: {name: "oab-tools", version}`.
- `notifications/initialized` (any message without an `id`) gets no answer.
- `ping` answers `{}`.
- `tools/list` answers `{tools: [{name, description, inputSchema}]}`.
- `tools/call` with `{name, arguments}` answers `{content: [{type: "text", text: "<JSON>"}], isError}`. The text is JSON. An engine refusal sets `isError: true` and the text is `{code, message}` with the shared error code.
- Garbage input is `-32700`; a missing method `-32600`; an unknown method `-32601`.

## Tools

`list_accounts`: no arguments. Result `{accounts: [{id, code, name, type, role, posting, active, parent, tax_code}]}`.

`trial_balance`: optional `as_of` (`YYYY-MM-DD`, else `bad_date`). Result: the trial balance with `rows` (`code, name, type, debit, credit, balance` as decimal strings) and totals. Drafts never count.

`health`: no arguments. Result `{ok, findings: [...]}` as in `Ledger::health()`.

`get_entry`: `id` or `key`. Result: the entry with `lines` (`account, debit, credit, memo`, amounts as decimal strings). `unknown_entry` when none.

`propose_entry`: required `key` (idempotency), `date`, `lines` (each `account` and one of `debit` or `credit`, optional `memo`); optional `memo`, `reference`. Other fields, including `status`, are dropped. Result: the proposal (`id`, `status: "pending"`, `preview`, `expires_at`, `replayed`). The same key and content returns the same proposal; the same key with other content is `key_conflict`. The entry is checked as if posted, so `unbalanced`, `unknown_account` and the like come back at once.

## Example

```
> {"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2024-11-05","capabilities":{}}}
> {"jsonrpc":"2.0","method":"notifications/initialized"}
> {"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"trial_balance","arguments":{"as_of":"2026-03-31"}}}
```

The exact schemas are returned by `tools/list`; `AgentTools::definitions()` is their source.
