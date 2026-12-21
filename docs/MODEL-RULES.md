# Model rules & `.bpm` internals

This page documents what Bizagi Modeler desktop writes into a `.bpm` file and the assumptions the CLI relies on.

## English

### File anatomy

A `.bpm` file is a ZIP archive:

```text
model.bpm (ZIP)
├── ModelInfo.xml            # versions, modified date
├── Participants.xml         # XPDL participants (usually empty)
├── Preferences.bpp
├── <package-guid>.diag      # nested ZIP
│   ├── Diagram.xml          # the model — XPDL 2.2 (namespace http://www.wfmc.org/2009/XPDL2.2)
│   ├── Actions.xml
│   ├── BPSimData.xml
│   ├── BPSimDataResult.xml
│   └── ExtendedAttributeValues.xml
└── Users/<name>/...         # per-user UI preferences
```

The CLI reads the first `*.diag` entry, extracts `Diagram.xml` in memory, edits it with `DOMDocument`, and writes the XML back into the nested ZIP and then the outer `.bpm`. Other archive entries are left byte-for-byte untouched.

### `Diagram.xml` structure

- `<Package Id Name>` root; `PackageHeader` (versions, dates), `RedefinableHeader` (author, version).
- `<Pools>` → `<Pool Id Name Process BoundaryVisible>`:
  - `Process` references a `<WorkflowProcess Id>` in `<WorkflowProcesses>`.
  - `<Lanes>` → `<Lane Id Name ParentPool>`; each lane and pool has `<NodeGraphicsInfos>` → `<NodeGraphicsInfo Width Height>` → `<Coordinates XCoordinate YCoordinate>`.
- `<WorkflowProcesses>` → `<WorkflowProcess Id Name>`:
  - `<ActivitySets>` → `<ActivitySet Id Name>` with its own empty/`<Activities>`/`<Transitions>`/`<Associations>`/`<Artifacts>`.
  - `<Activities>` → `<Activity Id Name>`:
    - `Implementation/Task` → task
    - `Route` → gateway (exclusive)
    - `Event/StartEvent` → start event
    - `Event/EndEvent` → end event
    - `BlockActivity ActivitySetId` → sub-process; the activity `Id` equals its `ActivitySet` `Id`
    - `<NodeGraphicsInfos>` holds absolute coordinates and size, plus optional text offsets.
  - `<Transitions>` → `<Transition Id From To Name>`:
    - `From`/`To` reference activity Ids in the same scope (process or activity set).
    - `<Condition Type="CONDITION"><Expression/></Condition>` for conditional flows; gateway branch labels are stored in `Transition@Name` as well (e.g. "Ya"/"Tidak").
    - `<ConnectorGraphicsInfos>` holds the polyline points.
- `<MessageFlows>` → `<MessageFlow Id Name Source Target>`: `Source`/`Target` reference either an activity Id or a pool Id (cross-pool links).

### Coordinates and lanes

- Activity `Coordinates` are **absolute** diagram coordinates (top-left of the shape).
- Pool `Coordinates` are absolute; **lane `Coordinates` are relative to their pool**. Absolute lane rectangle:

  ```text
  lane.x = pool.x + lane.x
  lane.y = pool.y + lane.y
  lane.w = lane.width
  lane.h = lane.height
  ```

- Lane membership is **geometric**: a node belongs to the lane containing its center point `(x + w/2, y + h/2)`. There is no lane id stored on the activity. Moving a node into another lane's Y range changes its lane.
- `ActivitySet` (expanded sub-process) contents use their **own local coordinate space**, unrelated to pool/lane coordinates — the CLI does not run lane checks or lane grouping for them.

### Editing safeguards

- Every mutation: parse `Diagram.xml` → edit DOM → serialize → re-parse to confirm well-formed XML → copy original `.bpm` to `<file>.bpm.bak` → write new nested `.diag` into a working copy → replace `.bpm`. If any step fails before replacement, the original stays intact.
- New activities clone an existing activity of the same type from the same file when available (preserving Bizagi's exact element order/extra fields), then override `Id`, `Name`, cleared description/documentation, coordinates, and size. If no template exists, a built-in minimal fallback structure is generated.
- New transitions and message flows clone an existing element of the same kind when available, then override `Id`, endpoints, `Name`, condition (for transitions), and replace the connector geometry with two points anchored on the shape boundaries (source boundary toward target center, and vice versa).
- `add --type=subprocess` creates the `BlockActivity` activity and a matching empty `ActivitySet` with the same Id. `add --subprocess="<node>"` targets that `ActivitySet`'s `Activities` list directly (coordinates are local to the activity set).
- Auto-placement appends after the rightmost existing node in the container (lane, pool, or activity set); it wraps to a new row when the lane/pool row overflows and emits a warning if no room remains.
- `move` recomputes connector points for every transition and message flow attached to the moved node.

### Bizagi desktop interaction

- Bizagi reads the file at open time and does not watch for external changes. Its own **Save** overwrites whatever is on disk.
- Recommended flow: save in Bizagi → close the diagram → run CLI mutations → reopen in Bizagi.
- If Bizagi keeps the file locked, the CLI's write fails at the copy step; the original `.bpm` is unchanged and a `.bak` exists.
- `.bpm.bak` and `.bpm.tmp` files may be left next to the model; `*.bpm.bak` is gitignored in this repository.

### Current limitations

- Pools and lanes cannot be created yet (renaming, moving nodes between lanes, and editing sub-process contents are supported).
- Message flows can be created, renamed, disconnected, moved with their endpoints, and validated — but multi-point routed paths are simplified to a straight two-point connector (Bizagi can re-route on open/edit).
- Only exclusive gateway (`Route`) is created by `add --type=gateway`; intermediate events, boundary events, pools of collaborators, and advanced loop types are not modeled.
- `show --json` / `ascii` are read-only snapshots of the current file.

---

## Bahasa Indonesia (ringkas)

- File `.bpm` adalah ZIP berisi `<guid>.diag` (ZIP lagi) dengan `Diagram.xml` berformat XPDL 2.2; entri lain (`ModelInfo.xml`, `Participants.xml`, `Users/...`, dll.) tidak diubah.
- `Pool@Process` menunjuk `WorkflowProcess`; `Lane` berada di dalam pool. Koordinat node absolut; koordinat lane relatif terhadap pool. Keanggotaan lane ditentukan secara geometris dari titik tengah node.
- Tipe `Activity`: `Implementation/Task` (task), `Route` (gateway), `Event/StartEvent`, `Event/EndEvent`, `BlockActivity` (sub-process; Id sama dengan `ActivitySet`).
- `Transition@From/To` merujuk node di scope yang sama; label gateway ada di `Transition@Name` plus `Condition Type="CONDITION"`. `MessageFlow` memakai `Source`/`Target` yang bisa Activity atau Pool.
- Isi `ActivitySet` punya ruang koordinat lokal sendiri → tidak dicek lane; bisa diisi lewat `add --subprocess="<node>"`.
- Setiap perubahan: validasi XML → backup `.bpm.bak` → tulis ulang `.diag` di salinan kerja → ganti `.bpm`. Jika gagal, file asli utuh.
- `move` ikut memperbarui titik connector transition dan message flow yang terhubung.
- Message flow (`Source`/`Target` node atau pool) bisa dibuat (`message-connect`), di-rename, diputus, dan divalidasi.
- Bizagi tidak hot-reload dan Save-nya menimpa perubahan luar: alur aman = save Bizagi → close → jalankan CLI → buka lagi.
- Batasan: belum bisa membuat pool/lane baru (rename sudah bisa), gateway hanya tipe exclusive, event menengah/boundary belum didukung.
