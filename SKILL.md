---
name: bizagi
description: >-
  Use when the user invokes /bizagi, asks to build, read, review, validate, or
  edit Bizagi Process Modeler (.bpm) diagrams in knowledge/bizagi — add/rename/
  delete tasks, gateways, events, sub-processes, connect flows or message flows,
  rename pools/lanes — or runs the bizagi.php CLI.
---

# Bizagi Process Modeler

Models are `.bpm` files from Bizagi Modeler desktop (XPDL 2.2 inside a nested ZIP). Never edit `.bpm` by hand. Always use the CLI located at `scripts/bizagi.php` inside this skill directory.

Resolve this skill's directory first (the client may show the base directory when the skill loads; otherwise `scripts/bizagi.php` is relative to this `SKILL.md`). Run from the project root:

```bash
php <skill-dir>/scripts/bizagi.php <command> ...
```

If the current working directory is the skill folder itself, `php scripts/bizagi.php <command> ...` is enough. On Windows use the same command (`php` must be on `PATH`). Requires PHP 8.0+ with the `zip` and `dom` extensions. No other dependencies.

Models default to `knowledge/bizagi/*.bpm` relative to the current working directory. Pass an explicit path when the user's `.bpm` is elsewhere. Do not create sidecar/derived files (no `.md`/`.json` exports) unless the user explicitly asks — output to stdout is enough.

## Route by intent

- **Read / explain a diagram**: `ascii <file>` (flow view grouped per POOL/LANE) and `show <file>` (structure, IDs, coords, lane of every node).
- **Review / correct**: `validate <file>` → list findings to the user → apply fixes with `rename`, `connect`, `disconnect`, `message-connect`, `add`, `delete`, `move`, `rename-pool`, `rename-lane` → `validate <file>` again until clean.
- **Build a diagram with the user**: clarify minimum facts first (pools/lanes, the 3–7 main steps, start/end, decision labels), then `add` + `connect` step by step, `validate` as you go. Use `--subprocess "<sub-process>"` to fill a sub-process.
- **CRUD on an existing diagram**: use the commands below; node selectors accept full GUID, 8-char GUID prefix, or exact (unique) name.
- **List available models**: `list` (defaults to `knowledge/bizagi`).

Add `--json` to `list`, `show`, `validate`, `add`, `rename`, `delete`, `connect`, `disconnect`, `message-connect`, `message-disconnect`, `message-rename`, `rename-pool`, `rename-lane`, `move` for machine-readable output.

## Commands

```bash
php <skill-dir>/scripts/bizagi.php list [--dir=knowledge/bizagi] [--json]
php <skill-dir>/scripts/bizagi.php show <file> [--json]
php <skill-dir>/scripts/bizagi.php ascii <file>
php <skill-dir>/scripts/bizagi.php validate <file> [--json]

php <skill-dir>/scripts/bizagi.php add <file> --type=task|start|end|gateway|subprocess --name="..." --pool="..." [--lane="..."] [--subprocess="..."] [--x= --y=] [--id=...]
php <skill-dir>/scripts/bizagi.php rename <file> <node> [--name="..."] [--description="..."] [--documentation="..."]
php <skill-dir>/scripts/bizagi.php delete <file> <node>
php <skill-dir>/scripts/bizagi.php connect <file> --from=<node> --to=<node> [--label="..."] [--condition] [--expression="..."] [--id=...]
php <skill-dir>/scripts/bizagi.php disconnect <file> --from=<node> --to=<node>
php <skill-dir>/scripts/bizagi.php message-connect <file> --from=<node|pool> --to=<node|pool> [--label="..."] [--id=...]
php <skill-dir>/scripts/bizagi.php message-disconnect <file> --from=<node|pool> --to=<node|pool> [--label="..."]
php <skill-dir>/scripts/bizagi.php message-rename <file> <message-flow> --name="..."
php <skill-dir>/scripts/bizagi.php rename-pool <file> <pool> --name="..."
php <skill-dir>/scripts/bizagi.php rename-lane <file> <lane> [--pool="..."] --name="..."
php <skill-dir>/scripts/bizagi.php move <file> <node> --x=<num> --y=<num>
```

`<file>` can be a path or a filename inside `knowledge/bizagi`. Full command reference: `docs/COMMANDS.md` in this skill's repository.

## Model rules (important)

- **Coordinates**: node `X/Y` are absolute diagram coordinates. Lane `X/Y` are relative to their pool, so absolute lane rect = `(pool.X + lane.X, pool.Y + lane.Y, lane.W, lane.H)`.
- **Lane membership is geometric**: Bizagi assigns a node to the lane containing its center point. To change a node's lane, `move` it into that lane's Y range (the CLI reports the resulting lane). When adding to a pool with lanes, pass `--lane`; the CLI places the node inside that lane after the rightmost existing node, wrapping to the next row when the lane is full and warning when it still overflows — adjust with `move`.
- **Pool ↔ process**: each Pool's `Process` attribute points to a `WorkflowProcess`; that process holds its `Activities` and `Transitions`. Each pool has its own process; sequence flows (`connect`) cannot cross pools — use `message-connect` for Message Flows.
- **Sub-process**: an `Activity` with `BlockActivity ActivitySetId` and a matching `<ActivitySet>` whose `Id` equals the activity's `Id`. The CLI's `add --type=subprocess` creates both. To add nodes inside a sub-process, pass `--subprocess="<sub-process node>"` (with `--pool`); their coordinates live in the ActivitySet's local space, so `--lane` does not apply. `connect` works between nodes in the same sub-process.
- **Events** (start/end) normally have an empty name. **Tasks, gateways, sub-processes must be named** (verb + object, e.g. "Buat Purchase Order (PO)"). Gateways are questions ("Disetujui?", "Ada vendor?").
- **Gateway branches**: every outgoing flow from a gateway must have a distinct label ("Ya"/"Tidak" or short condition). `connect` from a gateway automatically writes `Transition@Name` + `Condition Type="CONDITION"`. Use `--expression` only if a real expression is required.
- **Connectivity**: exactly 1 start event, at least 1 end event; every non-start node needs an incoming flow; every non-end node needs an outgoing flow; no unreachable nodes; every node must reach an end.
- **Cross-pool links** are Message Flows (`message-connect` / `message-disconnect` / `message-rename`), not sequence flows. `--from`/`--to` accept a node or a pool; use the `pool:` or `node:` prefix when a name is ambiguous. Message flow selectors for rename accept GUID, prefix, or unique label.
- **Pools and lanes**: rename with `rename-pool <pool> --name` and `rename-lane <lane> [--pool=<pool>] --name`. Creating pools/lanes is not supported.
- **Sub-process contents** are validated in their own scope (no lane checks there).

## Review checklist (BPMN quality)

Besides `validate`, judge semantics and report concrete suggestions:

- Single start event; end states explicit; no dead-end task; no orphan node.
- Gateway worded as a question; branches labeled, mutually exclusive; loop-back returns to the correct step.
- Task names are verb + object; lanes reflect real PIC/role; no activity outside lanes.
- Sub-process contents consistent; unused ActivitySets flagged.
- If a pool is empty ("Main Process"/external), say so instead of inventing nodes.

## Safety / Bizagi desktop workflow

1. **Prefer closing the diagram in Bizagi before any mutating command** (`add`, `rename`, `delete`, `connect`, `disconnect`, `message-connect`, `message-disconnect`, `message-rename`, `rename-pool`, `rename-lane`, `move`). Bizagi does not hot-reload and its own Save overwrites external edits. If the user keeps Bizagi open, they must not Save from the old window after agent edits — they must close without saving and reopen. Reopen the file in Bizagi after edits to see changes.
2. Every save writes `<file>.bpm.bak` (previous version) and validates the XML before replacing the `.bpm`. If writing fails, the original is untouched.
3. After edits, run `validate <file>` and report remaining errors/warnings.
4. If the user says a change didn't show up in Bizagi, check they reopened the file and didn't Save over it from an older open window.

## ASCII output conventions

When you present a diagram back to the user (and `ascii` already formats this way), keep this notation:

```
LEGEND: (O) Start Event  ((X)) End Event  [ Task ]  [+ Sub-Process ]  <?> Exclusive Gateway  ──> Sequence Flow  --label-->  - - > Message Flow
POOL: <pool name>
  lanes: <lane 1>, <lane 2>
  LANE: <lane name>
    [ Task name ] {shortid}
  FLOWS
    [ Task name ] {shortid} ──> <?> Decision? {shortid}
    <?> Decision? {shortid} --Ya--> [ Next task ] {shortid}
## Sub-Process: <name> {shortid} (POOL: <pool name>)
```

If asked to edit a diagram in chat, show the complete updated diagram (all pools/lanes/flows) before or after running the CLI.
