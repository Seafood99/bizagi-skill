# Commands

Run from the project root (or from the skill folder with `scripts/bizagi.php`):

```bash
php <skill-dir>/scripts/bizagi.php <command> [args]
```

Common conventions:

- `<file>` may be a direct path or a filename inside `knowledge/bizagi` (`model` → `knowledge/bizagi/model.bpm`).
- `<node>` may be a full GUID, an 8-character GUID prefix, or an exact (unique) node name. Ambiguous selectors return an error listing matches.
- `--opt value` and `--opt=value` are both accepted. Boolean flags such as `--json` and `--condition` take no value.
- Every mutating command (`add`, `rename`, `delete`, `connect`, `disconnect`, `move`) validates the XML and writes `<file>.bpm.bak` before replacing the `.bpm`.
- Exit code `0` on success, `1` on error. `validate` exits `1` when it reports errors.

---

## Read commands

### `list [--dir=knowledge/bizagi] [--json]`

Lists `.bpm` files in a directory with pool/lane/node/flow counts and modification time.

```bash
php scripts/bizagi.php list
```

### `show <file> [--json]`

Prints package info, every pool with its lanes, every process/activity-set scope, each node (`type`, name, lane, coordinates, size, short id), every transition, and message flows. With `--json` returns the full structured summary.

### `ascii <file>`

Renders the model as an ASCII flow diagram grouped by `POOL:` → `LANE:`, with a legend and `## Sub-Process:` sections for `ActivitySet` contents. Sub-process node coordinates are local to their activity set, so they are shown without lane grouping.

### `validate <file> [--json]`

Runs structural BPMN checks and prints `[ERROR]`, `[WARN]`, `[INFO]` findings followed by counts. `--json` returns:

```json
{
  "file": "...",
  "errors": 0,
  "warnings": 1,
  "infos": 3,
  "issues": [
    { "severity": "warn", "code": "NO_OUTGOING", "message": "...", "ref": "node-guid" }
  ]
}
```

Codes reported:

| Severity | Code | Meaning |
| --- | --- | --- |
| error | `POOL_PROCESS_MISSING` | Pool references a missing `WorkflowProcess` |
| error | `DUPLICATE_NODE_ID` | Two activities share an Id |
| error | `UNNAMED_NODE` | Task/gateway/sub-process has no name |
| error | `NO_START` / `NO_END` | Scope lacks a start / end event |
| error | `TRANSITION_FROM_MISSING` / `TRANSITION_TO_MISSING` | Transition points to a node not in its scope |
| error | `SUBPROCESS_SET_MISSING` | `BlockActivity` references a missing `ActivitySet` |
| error | `MESSAGE_FLOW_SOURCE_MISSING` / `MESSAGE_FLOW_TARGET_MISSING` | MessageFlow endpoint not found |
| warn | `ORPHAN_PROCESS` | `WorkflowProcess` not used by any pool |
| warn | `UNKNOWN_NODE_TYPE` | Activity type not recognized |
| warn | `NODE_OUTSIDE_LANES` | Process-scope node center is outside every lane |
| warn | `NO_INCOMING` / `NO_OUTGOING` | Non-start node has no incoming / non-end node has no outgoing flow |
| warn | `GATEWAY_BRANCH` | Gateway has fewer than 2 outgoing flows |
| warn | `GATEWAY_UNLABELED_FLOW` | Gateway outgoing flow has no label/expression |
| warn | `GATEWAY_DUPLICATE_LABEL` | Two gateway branches share the same label |
| warn | `MULTIPLE_START` | More than one start event in a scope |
| warn | `UNREACHABLE` | Node cannot be reached from a start event |
| warn | `NO_PATH_TO_END` | Node cannot reach an end event |
| warn | `SELF_LOOP` | Transition connects a node to itself |
| warn | `DUPLICATE_FLOW` | Multiple transitions between the same two nodes |
| warn | `UNUSED_ACTIVITY_SET` | `ActivitySet` not referenced by a sub-process activity |
| info | `EMPTY_PROCESS` | Process has no activities |

---

## Mutating commands

### `add <file> --type=<type> --name="..." --pool="..." [--lane="..."] [--x=N --y=N] [--id=GUID] [--json]`

Creates an activity in the pool's main `WorkflowProcess`.

- `--type`: `task`, `start`, `end`, `gateway`, or `subprocess`.
- `--name`: required for `task`, `gateway`, `subprocess`; optional (usually empty) for `start`/`end`.
- `--pool`: pool name, full GUID, or unique GUID prefix.
- `--lane`: required when the pool has lanes and no `--x/--y` is given. The node is placed inside the lane after the rightmost existing node in that lane.
- `--x/--y`: explicit absolute diagram coordinates (both required). If the pool has lanes, the resulting lane is derived from the node center.
- `--id`: optional GUID; generated as UUID v4 otherwise.
- `subprocess` also creates a matching empty `ActivitySet` with the same Id.
- Default sizes: task/subprocess 90×60, gateway 40×40, start/end 30×30.

Example:

```bash
php scripts/bizagi.php add model.bpm --type=task --name="Archive PO" --pool="Company" --lane="Manager" --json
```

### `rename <file> <node> [--name="..."] [--description="..."] [--documentation="..."] [--json]`

Updates the node's `Name` attribute, `Description`, and/or `Documentation` text. At least one flag is required.

### `delete <file> <node> [--json]`

Removes the activity, every transition in its scope referencing it, any `MessageFlow` referencing it as `Source`/`Target`, and — for a sub-process — its matching `ActivitySet`. Reports how many flows were removed.

### `connect <file> --from=<node> --to=<node> [--label="..."] [--condition] [--expression="..."] [--id=GUID] [--json]`

Creates a sequence flow between two nodes in the same scope (same pool/process or same sub-process `ActivitySet`). Connecting across pools is rejected — use a Message Flow (not supported yet).

- `--label`: stored in `Transition@Name`; for gateway sources this is the branch label ("Ya", "Tidak", ...).
- If the source is a gateway (or `--condition` is passed), `Condition Type="CONDITION"` with an `<Expression>` element is written automatically. `--expression` fills the expression text.
- A simple straight-line connector geometry is generated between node edges; ports are omitted so Bizagi can route the line.
- Fails if a transition between the same pair already exists.

### `disconnect <file> --from=<node> --to=<node> [--json]`

Removes every transition from `<from>` to `<to>` in the from-node's scope. Fails if none exist.

### `move <file> <node> --x=N --y=N [--json]`

Sets the node's `Coordinates` (and updates label text offsets if present). Lane membership is geometric, so moving into another lane's Y range moves the node to that lane; the resulting lane is reported.

---

## Bahasa Indonesia (ringkas)

- `<file>` bisa path langsung atau nama file di `knowledge/bizagi`; `<node>` bisa GUID penuh, 8 karakter awal GUID, atau nama unik.
- `list` / `show` / `ascii` / `validate` untuk membaca dan mengecek. `validate` keluar dengan kode 1 jika ada error.
- `add` butuh `--name` untuk task/gateway/subprocess, `--pool`, dan `--lane` jika pool punya lane (kecuali memberi `--x/--y`). `subprocess` otomatis membuat `ActivitySet`.
- `rename` mengubah nama/description/documentation; `delete` menghapus node sekaligus flow yang terkait (dan `ActivitySet` untuk sub-process); `connect`/`disconnect` untuk alur; `move` untuk koordinat (sekaligus pindah lane secara geometris).
- `connect` dari gateway otomatis menulis kondisi (`Condition Type="CONDITION"`); `--label` jadi nama cabang.
- Semua command yang mengubah file menulis backup `<file>.bpm.bak` dan memvalidasi XML sebelum menyimpan.
- Tambahkan `--json` untuk output JSON.
