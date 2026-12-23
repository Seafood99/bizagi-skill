---
name: bizagi
description: >-
  Use for /bizagi or Bizagi Process Modeler (.bpm) work: read, validate, review,
  and CRUD nodes, flows, message flows, sub-processes, and pools/lanes with
  scripts/bizagi.php.
---

# Bizagi Process Modeler

`.bpm` is Bizagi Modeler desktop's format (XPDL 2.2 inside a nested ZIP). Never edit it by hand; always use `scripts/bizagi.php` from this skill directory. Resolve the skill directory (shown on load, or relative to this file), then run from the project root:

```bash
php <skill-dir>/scripts/bizagi.php <command> ...
```

Requires PHP 8.0+ with `zip` and `dom`. Models default to `knowledge/bizagi/*.bpm` (cwd-relative); paths may be explicit. Do not create sidecar/derived files unless asked.

## Intent routing

- **Read**: `ascii <file>` (flow per POOL/LANE) or `show <file>` (structure, coords, ids).
- **Review/fix**: `validate <file>` → report → fix (`rename`, `connect`, `disconnect`, `message-*`, `add`, `delete`, `move`, `rename-pool`, `rename-lane`) → re-validate.
- **Build**: clarify pools/lanes, main steps, start/end, decision labels; then `add` + `connect`; `--subprocess="<node>"` fills a sub-process.
- **List models**: `list`.

`--json` works on all commands. Node selectors: full GUID, 8-char prefix, or unique name. Message-flow selectors: GUID, prefix, or unique label. Message endpoints: node or pool (`pool:` / `node:` prefix when ambiguous).

## Token efficiency

- Keep CLI output small: `ascii` accepts `--pool="..."`, `--lane="..."`, `--no-flows`, `--no-empty`; `show` accepts `--pool="..."`, `--no-empty`. Prefer `ascii` over `show --json`.
- `validate <file> --summary` prints counts only; omit it when you need the issue list.
- Read `docs/COMMANDS.md` only for exact flags; don't paste large CLI output into chat.

## Commands

```bash
CLI="php <skill-dir>/scripts/bizagi.php"
$CLI list [--dir=...] [--json]
$CLI show <file> [--pool="..."] [--no-empty] [--json]
$CLI ascii <file> [--pool="..."] [--lane="..."] [--no-flows] [--no-empty]
$CLI validate <file> [--summary] [--json]
$CLI add <file> --type=task|start|end|gateway|subprocess --name="..." --pool="..." [--lane="..."] [--subprocess="..."] [--x= --y=] [--id=...]
$CLI rename <file> <node> [--name="..."] [--description="..."] [--documentation="..."]
$CLI delete <file> <node>
$CLI connect <file> --from=<node> --to=<node> [--label="..."] [--condition] [--expression="..."] [--id=...]
$CLI disconnect <file> --from=<node> --to=<node>
$CLI message-connect <file> --from=<node|pool> --to=<node|pool> [--label="..."] [--id=...]
$CLI message-disconnect <file> --from=<node|pool> --to=<node|pool> [--label="..."]
$CLI message-rename <file> <mf> --name="..."
$CLI rename-pool <file> <pool> --name="..."
$CLI rename-lane <file> <lane> [--pool="..."] --name="..."
$CLI move <file> <node> --x=<num> --y=<num>
```

## Model rules

- Node `X/Y` are absolute; lane `X/Y` are relative to their pool (`abs = pool + lane`). Lane membership is geometric (node center); `move` changes lane. `add` in a lane places after the rightmost node, wraps rows, and warns when full.
- Each pool maps to one `WorkflowProcess` (its activities/transitions). Sequence flows cannot cross pools — use message flows.
- Sub-process = `BlockActivity` + `ActivitySet` with the same Id. `--subprocess="<node>"` adds nodes inside it (local coordinates, no lane); `connect` works inside the same scope.
- Events usually have empty names. Tasks/gateways/sub-processes must be named (verb + object); gateways are questions ("Disetujui?"). Gateway outgoing flows need distinct labels; `connect` from a gateway writes `Transition@Name` + `Condition`.
- Exactly 1 start event, >=1 end; non-start nodes need incoming flow, non-end nodes need outgoing; no unreachable nodes; every node must reach an end.
- Rename pools/lanes with `rename-pool` / `rename-lane`; creating pools/lanes is not supported.

## Review checklist

Single start, explicit ends, no dead ends/orphans; gateways as questions with exclusive labeled branches; task names verb + object; lanes match real roles; sub-process contents consistent; call out empty pools instead of inventing nodes.

## Bizagi desktop safety

- Close the diagram in Bizagi before mutating commands (no hot-reload; its Save overwrites external edits). If kept open: never Save from the old window after edits — close without saving and reopen.
- Every save validates the XML and writes `<file>.bpm.bak`; failures leave the original untouched. Run `validate` after edits.
