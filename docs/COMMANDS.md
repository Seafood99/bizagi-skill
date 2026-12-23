# Commands

Run from the project root (or from the skill folder with `scripts/bizagi.php`):

```bash
php <skill-dir>/scripts/bizagi.php <command> [args]
```

Common conventions:

- `<file>` may be a direct path or a filename inside `knowledge/bizagi` (`model` → `knowledge/bizagi/model.bpm`).
- `<node>` may be a full GUID, an 8-character GUID prefix, or an exact (unique) node name. Ambiguous selectors return an error listing matches.
- A message flow `<message-flow>` selector may be a full GUID, a GUID prefix, or a unique label (`Name`).
- A message flow endpoint accepts a node or a pool. Prefix with `pool:` or `node:` when a name exists on both.
- `--opt value` and `--opt=value` are both accepted. Boolean flags such as `--json` and `--condition` take no value.
- Every mutating command (`add`, `rename`, `delete`, `connect`, `disconnect`, `message-connect`, `message-disconnect`, `message-rename`, `rename-pool`, `rename-lane`, `move`) validates the XML and writes `<file>.bpm.bak` before replacing the `.bpm`.
- Exit code `0` on success, `1` on error. `validate` exits `1` when it reports errors.

---

## Read commands

### `list [--dir=knowledge/bizagi] [--json]`

Lists `.bpm` files in a directory with pool/lane/node/flow counts and modification time.

```bash
php scripts/bizagi.php list
```

### `show <file> [--pool="..."] [--no-empty] [--json]`

Prints package info, every pool with its lanes, every process/activity-set scope, each node (`type`, name, lane, coordinates, size, short id), every transition, and message flows. `--pool` limits output to one pool (and message flows touching it); `--no-empty` hides empty pools and empty sub-process sections. With `--json` returns the (filtered) structured summary.

### `ascii <file> [--pool="..."] [--lane="..."] [--no-flows] [--no-empty]`

Renders the model as an ASCII flow diagram grouped by `POOL:` → `LANE:`, with a legend and `## Sub-Process:` sections for `ActivitySet` contents. Sub-process node coordinates are local to their activity set, so they are shown without lane grouping.

Token-saving filters:

- `--pool="..."` — only that pool (message flows touching it included).
- `--lane="..."` — only process-scope nodes in that lane and flows touching them (sub-process sections hidden). Use `--pool` too when lane names repeat.
- `--no-flows` — omit all `FLOWS` sections (nodes only).
- `--no-empty` — skip empty pools and empty sub-process sections.

### `validate <file> [--summary] [--json]`

Runs structural BPMN checks and prints `[ERROR]`, `[WARN]`, `[INFO]` findings followed by counts. `--summary` prints only the final counts line; `--json` returns the full result:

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

### `add <file> --type=<type> --name="..." --pool="..." [--lane="..."] [--subprocess="..."] [--x=N --y=N] [--id=GUID] [--json]`

Creates an activity in the pool's main `WorkflowProcess`, or inside a sub-process when `--subprocess` is given.

- `--type`: `task`, `start`, `end`, `gateway`, or `subprocess`.
- `--name`: required for `task`, `gateway`, `subprocess`; optional (usually empty) for `start`/`end`.
- `--pool`: pool name, full GUID, or unique GUID prefix.
- `--lane`: required when the pool has lanes and no `--x/--y` is given. The node is placed inside the lane after the rightmost existing node; if the row would overflow the lane, it wraps to a new row. If the lane is full, the node is still placed after the rightmost node with a warning — use `move` to fix.
- `--subprocess="<node>"`: add the node inside that sub-process's `ActivitySet` instead of the main process. Coordinates are local to the activity set; `--lane` is rejected. The first node defaults to `(80, 80)`; later ones go after the rightmost node of the activity set.
- `--x/--y`: explicit coordinates (both required). In a pool with lanes, the lane is derived from the node center.
- `--id`: optional GUID; generated as UUID v4 otherwise.
- `subprocess` also creates a matching empty `ActivitySet` with the same Id.
- Default sizes: task/subprocess 90×60, gateway 40×40, start/end 30×30.

Examples:

```bash
php scripts/bizagi.php add model.bpm --type=task --name="Archive PO" --pool="Company" --lane="Manager" --json
php scripts/bizagi.php add model.bpm --type=task --name="Check stock" --pool="Company" --subprocess="Fulfil order" --json
```

### `rename <file> <node> [--name="..."] [--description="..."] [--documentation="..."] [--json]`

Updates the node's `Name` attribute, `Description`, and/or `Documentation` text. At least one flag is required.

### `delete <file> <node> [--json]`

Removes the activity, every transition in its scope referencing it, any `MessageFlow` referencing it as `Source`/`Target`, and — for a sub-process — its matching `ActivitySet`. Reports how many flows were removed.

### `connect <file> --from=<node> --to=<node> [--label="..."] [--condition] [--expression="..."] [--id=GUID] [--json]`

Creates a sequence flow between two nodes in the same scope (same pool/process or same sub-process `ActivitySet`). Connecting across pools is rejected — use `message-connect`.

- `--label`: stored in `Transition@Name`; for gateway sources this is the branch label ("Ya", "Tidak", ...).
- If the source is a gateway (or `--condition` is passed), `Condition Type="CONDITION"` with an `<Expression>` element is written automatically. `--expression` fills the expression text.
- A straight connector is generated from the source shape boundary toward the target center; ports are omitted so Bizagi can route the line.
- Fails if a transition between the same pair already exists.

### `disconnect <file> --from=<node> --to=<node> [--json]`

Removes every transition from `<from>` to `<to>` in the from-node's scope. Fails if none exist.

### `move <file> <node> --x=N --y=N [--json]`

Sets the node's `Coordinates` (and updates label text offsets if present). Lane membership is geometric, so moving into another lane's Y range moves the node to that lane; the resulting lane is reported.

Connected sequence flows and message flows that reference the moved node have their connector points recomputed automatically; the result lists `updated_flows` and `updated_message_flows`.

### `message-connect <file> --from=<node|pool> --to=<node|pool> [--label="..."] [--id=GUID] [--json]`

Creates a Message Flow (`<MessageFlow Source Target>`) between any two endpoints in the diagram:

- Endpoints may be activities or pools, e.g. `--from="Send PO to Vendor" --to="pool:Vendor" --label="PO"`.
- Use the `pool:` or `node:` prefix if a name exists on both a pool and a node.
- `--label` maps to `MessageFlow@Name`; `--id` is optional (UUID v4 otherwise).
- A connector geometry is generated between the endpoints; Bizagi can re-route it.
- Fails if an identical message flow (same source, target, and label) already exists.

### `message-disconnect <file> --from=<node|pool> --to=<node|pool> [--label="..."] [--json]`

Removes all matching message flows in that direction. `--label` narrows the deletion to a specific label. Fails if none match.

### `message-rename <file> <message-flow> --name="..." [--json]`

Renames a message flow (its `Name` attribute). `<message-flow>` is a GUID, a GUID prefix, or a unique existing label.

### `rename-pool <file> <pool> --name="..." [--json]`

Renames a pool and its associated `WorkflowProcess`. Ids are unchanged, so nodes and flows stay intact.

### `rename-lane <file> <lane> [--pool="..."] --name="..." [--json]`

Renames a lane. Lane names may repeat across pools — pass `--pool` when ambiguous.

---

## Bahasa Indonesia (ringkas)

- `<file>` bisa path langsung atau nama file di `knowledge/bizagi`; `<node>` bisa GUID penuh, 8 karakter awal GUID, atau nama unik.
- `list` / `show` / `ascii` / `validate` untuk membaca dan mengecek. `validate` keluar dengan kode 1 jika ada error. Hemat token: `ascii --pool/--lane/--no-flows/--no-empty`, `show --pool/--no-empty`, `validate --summary`.
- `add` butuh `--name` untuk task/gateway/subprocess, `--pool`, dan `--lane` jika pool punya lane (kecuali memberi `--x/--y`). `subprocess` otomatis membuat `ActivitySet`. Tambahkan `--subprocess="<nama>"` untuk menaruh node di dalam sub-process (koordinat lokal, tanpa `--lane`). Penempatan otomatis pindah baris jika lane penuh, dan memberi warning jika masih meluber (rapikan dengan `move`).
- `rename` mengubah nama/description/documentation; `delete` menghapus node sekaligus flow yang terkait (dan `ActivitySet` untuk sub-process); `connect`/`disconnect` untuk alur; `move` untuk koordinat (sekaligus pindah lane secara geometris dan memperbarui titik connector flow/message flow yang terhubung).
- `connect` dari gateway otomatis menulis kondisi (`Condition Type="CONDITION"`); `--label` jadi nama cabang.
- `message-connect` / `message-disconnect` / `message-rename` untuk Message Flow lintas endpoint (node atau pool; pakai prefix `pool:` / `node:` bila ambigu).
- `rename-pool` dan `rename-lane` untuk ganti nama pool/lane (membuat pool/lane baru belum didukung).
- Semua command yang mengubah file menulis backup `<file>.bpm.bak` dan memvalidasi XML sebelum menyimpan.
- Tambahkan `--json` untuk output JSON.
