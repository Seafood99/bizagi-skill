# bizagi-skill

An [Agent Skill](https://agentskills.io/) that lets AI coding agents read, validate, review, and edit **Bizagi Modeler** (`.bpm`) diagrams directly — no manual XML editing, no export/import round-trips.

Works with any Agent Skills-compatible client: **Command Code**, **Antigravity**, **VS Code / GitHub Copilot**, and others. The skill is a single `SKILL.md` plus one dependency-free PHP script.

---

## English

### What it does

- **Read**: `ascii` renders the diagram as an ASCII flow grouped by pool/lane; `show` lists pools, lanes, nodes, coordinates, flows and message flows.
- **Review**: `validate` runs structural BPMN checks (missing start/end, orphan nodes, unreachable nodes, gateway branches/labels, dangling sub-processes, message-flow endpoints, nodes outside lanes). The agent then applies a semantic review checklist.
- **CRUD**: add tasks/start/end/gateways/sub-processes (including inside a sub-process), rename, delete, connect/disconnect sequence flows, create/rename/remove message flows, rename pools/lanes, move nodes (connected flows follow). Every write backs up the previous file to `<file>.bpm.bak` and re-validates the XML before replacing the `.bpm`.

### Requirements

- PHP **8.0+** CLI on `PATH` with the `zip` and `dom` extensions (standard in most PHP installs; on Windows the `php.exe` from php.net ships them).
- A `.bpm` file created by **Bizagi Process Modeler** desktop.
- No Composer/npm dependencies.

### Install

Clone or copy this repository as a skill folder named `bizagi` in a location your agent scans for Agent Skills:

| Agent | Project / workspace | Personal / global |
| --- | --- | --- |
| **Command Code** | `.agents/skills/bizagi/` (or `.commandcode/skills/bizagi/`) | `~/.commandcode/skills/bizagi/` |
| **Antigravity** (App / IDE / CLI) | `.agents/skills/bizagi/` | `~/.gemini/config/skills/bizagi/` |
| **VS Code + GitHub Copilot** | `.github/skills/bizagi/` | `~/.copilot/skills/bizagi/` or `~/.agents/skills/bizagi/` |
| **Other Agent Skills clients** | wherever the client loads skills | wherever the client loads skills |

Example (project-level, Antigravity / Command Code):

```bash
git clone https://github.com/Seafood99/bizagi-skill .agents/skills/bizagi
```

Example (VS Code workspace):

```bash
git clone https://github.com/Seafood99/bizagi-skill .github/skills/bizagi
```

The skill folder must contain `SKILL.md` at its root; the directory name should match the frontmatter name (`bizagi`).

### Quick start

Put your models in `knowledge/bizagi/` (or keep them anywhere and pass the path). Then add a short note to your project's `AGENTS.md` or project knowledge so the agent knows where diagrams live:

```md
## Bizagi models
Bizagi Modeler diagrams live in `knowledge/bizagi/*.bpm`. Use the `bizagi` skill to read, validate, and edit them.
```

From the project root:

```bash
php .agents/skills/bizagi/scripts/bizagi.php list
php .agents/skills/bizagi/scripts/bizagi.php ascii "knowledge/bizagi/model.bpm"
php .agents/skills/bizagi/scripts/bizagi.php validate "knowledge/bizagi/model.bpm"
```

Example `ascii` output:

```text
LEGEND: (O) Start Event  ((X)) End Event  [ Task ]  [+ Sub-Process ]  <?> Exclusive Gateway  ──> Sequence Flow  --label-->  - - > Message Flow

POOL: Company
  lanes: Requester, Manager
  LANE: Requester
    (O) {a0000001}
    [Create Purchase Request] {a0000002}
    <?> Approved? {a0000003}
  LANE: Manager
    [Send PO to Vendor] {a0000004}
    ((X)) Rejected {a0000005}
    ((X)) Done {a0000006}
  FLOWS
    (O) {a0000001} ──> [Create Purchase Request] {a0000002}
    [Create Purchase Request] {a0000002} ──> <?> Approved? {a0000003}
    <?> Approved? {a0000003} --Approved--> [Send PO to Vendor] {a0000004}
    <?> Approved? {a0000003} --Rejected--> ((X)) Rejected {a0000005}
    [Send PO to Vendor] {a0000004} ──> ((X)) Done {a0000006}
```

Try the bundled synthetic fixture (`examples/sample.bpm`) before using your own model.

### Commands

| Command | Purpose |
| --- | --- |
| `list [--dir=knowledge/bizagi]` | List `.bpm` models with pool/lane/node/flow counts |
| `show <file> [--pool=...] [--no-empty]` | Structure, IDs, coordinates, lanes, docs, message flows |
| `ascii <file> [--pool=...] [--lane=...] [--no-flows] [--no-empty]` | ASCII flow view grouped by pool and lane (filters keep output small) |
| `validate <file> [--summary]` | Structural BPMN lint (exit code 1 when errors exist; `--summary` = counts only) |
| `add <file> --type=task\|start\|end\|gateway\|subprocess --name=... --pool=... [--lane=...] [--subprocess=...] [--x= --y=]` | Create a node (sub-process also creates its `ActivitySet`; `--subprocess` adds inside it) |
| `rename <file> <node> [--name=...] [--description=...] [--documentation=...]` | Rename / edit docs |
| `delete <file> <node>` | Delete node and its flows (sub-process removes its `ActivitySet`) |
| `connect <file> --from=<node> --to=<node> [--label=...] [--condition] [--expression=...]` | Create a sequence flow; gateway source auto-writes condition metadata |
| `disconnect <file> --from=<node> --to=<node>` | Remove a sequence flow |
| `message-connect <file> --from=<node\|pool> --to=<node\|pool> [--label=...]` | Create a cross-pool/message flow |
| `message-disconnect <file> --from=<node\|pool> --to=<node\|pool> [--label=...]` | Remove matching message flows |
| `message-rename <file> <message-flow> --name=...` | Rename a message flow |
| `rename-pool <file> <pool> --name=...` | Rename a pool and its process |
| `rename-lane <file> <lane> [--pool=...] --name=...` | Rename a lane |
| `move <file> <node> --x=... --y=...` | Move a node (changes lane by geometry; updates connected connectors) |

Add `--json` for machine-readable output. `<node>` accepts a full GUID, an 8-character GUID prefix, or a unique node name. See [docs/COMMANDS.md](docs/COMMANDS.md) for the full reference and [docs/MODEL-RULES.md](docs/MODEL-RULES.md) for the `.bpm`/XPDL internals and limitations.

For agents, output size can be trimmed with `ascii --pool/--lane/--no-flows/--no-empty`, `show --pool/--no-empty`, and `validate --summary`; `SKILL.md` already steers the agent to use them.

### Bizagi desktop workflow (important)

- Bizagi does **not** hot-reload an open diagram and its own **Save** overwrites external edits. Before letting the agent edit, close the diagram in Bizagi (or at minimum never Save from the old window afterwards — close without saving and reopen). Reopen the file in Bizagi to see changes.
- Save in Bizagi first so the `.bpm` on disk is current before the agent reads it.
- Every mutation leaves `<file>.bpm.bak`. Restore by copying it back if needed.
- If Bizagi locks the file, the CLI write fails safely and the original remains intact.

### Review: what "correct" means

- **Mechanical checks** come from `validate` (hard-coded BPMN/XPDL rules): start/end events, connectivity, gateway labels, sub-process references, message-flow endpoints, lane containment.
- **Semantic checks** come from the agent reading the ASCII/structure and applying the checklist in `SKILL.md` (gateway as a question, verb+object task names, lane responsibility). Domain-specific correctness depends on the project docs/conversation — the CLI has no built-in process rules for your organization.

### Limitations

- Creating pools and lanes is not supported yet (rename, lane movement, and sub-process contents are supported); create new pools/lanes in Bizagi.
- Message flow geometry is simplified to a straight two-point connector; Bizagi can re-route it when editing.
- Auto-placement is a simple flow layout (after the rightmost node; wraps rows when a lane/pool fills up); use `move` to fine-tune.
- Only exclusive gateways (`Route`) are created by `add`; intermediate/boundary events, collaborators, and advanced loop types are not modeled.

### Development

```bash
php -l scripts/bizagi.php
bash tests/smoke.sh
```

`tests/smoke.sh` copies `examples/sample.bpm` to a temp directory, exercises every command, and asserts `validate` stays at zero errors. GitHub Actions runs lint + smoke tests on PHP 8.0, 8.3, and 8.5 (`.github/workflows/ci.yml`).

`examples/sample.bpm` is a fully synthetic diagram (Company pool, Requester/Manager lanes, approval gateway) — safe to use as a test fixture.

### License

MIT — see [LICENSE](LICENSE).

---

## Bahasa Indonesia

### Apa ini

Agent Skill untuk **Bizagi Modeler** (`.bpm`): agent bisa membaca, memvalidasi, mereview, dan mengubah diagram langsung tanpa edit XML manual atau ekspor/impor ulang. Kompatibel dengan klien Agent Skills: **Command Code**, **Antigravity**, **VS Code / GitHub Copilot**, dan lainnya. Isinya cuma `SKILL.md` + satu script PHP tanpa dependency.

### Fitur

- **Baca**: `ascii` menampilkan alur ASCII per pool/lane (bisa difilter `--pool`, `--lane`, `--no-flows`, `--no-empty`); `show` menampilkan struktur, ID, koordinat, lane, flow, message flow (`--pool`, `--no-empty`).
- **Review**: `validate` mengecek masalah struktural BPMN (start/end hilang, node yatim/tak terjangkau, cabang gateway tanpa label, sub-process menggantung, endpoint message flow, node di luar lane); `--summary` hanya menampilkan jumlah. Agent lalu menilai semantik dengan checklist di `SKILL.md`.
- **CRUD**: tambah task/start/end/gateway/sub-process (termasuk di dalam sub-process), rename, delete, connect/disconnect flow, buat/rename/hapus message flow, rename pool/lane, move node (connector flow ikut menyesuaikan). Setiap penyimpanan membuat backup `<file>.bpm.bak` dan memvalidasi XML sebelum menimpa `.bpm`.

### Kebutuhan

- PHP **8.0+** CLI di `PATH` dengan ekstensi `zip` dan `dom` (bawaan build PHP standar).
- File `.bpm` dari **Bizagi Process Modeler** desktop.
- Tanpa dependency Composer/npm.

### Instalasi

Clone/copy repo ini sebagai folder skill bernama `bizagi` di lokasi yang dipindai agent kamu:

| Agent | Project / workspace | Personal / global |
| --- | --- | --- |
| **Command Code** | `.agents/skills/bizagi/` (atau `.commandcode/skills/bizagi/`) | `~/.commandcode/skills/bizagi/` |
| **Antigravity** (App / IDE / CLI) | `.agents/skills/bizagi/` | `~/.gemini/config/skills/bizagi/` |
| **VS Code + GitHub Copilot** | `.github/skills/bizagi/` | `~/.copilot/skills/bizagi/` atau `~/.agents/skills/bizagi/` |
| **Klien Agent Skills lain** | lokasi skill klien masing-masing | lokasi skill klien masing-masing |

Contoh (project-level):

```bash
git clone https://github.com/Seafood99/bizagi-skill .agents/skills/bizagi
```

Untuk VS Code workspace, pakai `.github/skills/bizagi`.

### Mulai cepat

Taruh model di `knowledge/bizagi/` (atau di mana pun, cukup berikan path-nya). Lalu tambahkan catatan singkat di `AGENTS.md` atau knowledge proyek supaya agent tahu lokasi diagram:

```md
## Model Bizagi
Diagram Bizagi Modeler ada di `knowledge/bizagi/*.bpm`. Gunakan skill `bizagi` untuk membaca, memvalidasi, dan mengeditnya.
```

Dari root proyek:

```bash
php .agents/skills/bizagi/scripts/bizagi.php list
php .agents/skills/bizagi/scripts/bizagi.php ascii "knowledge/bizagi/model.bpm"
php .agents/skills/bizagi/scripts/bizagi.php validate "knowledge/bizagi/model.bpm"
```

Coba dulu fixture sintetis `examples/sample.bpm` sebelum memakai model asli. Ringkasan command ada di tabel atas; referensi lengkap di [docs/COMMANDS.md](docs/COMMANDS.md), detail format dan batasan di [docs/MODEL-RULES.md](docs/MODEL-RULES.md).

### Alur kerja dengan Bizagi desktop (penting)

- Bizagi **tidak** hot-reload diagram yang sedang terbuka dan tombol **Save**-nya menimpa perubahan eksternal. Sebelum agent mengedit, tutup diagram di Bizagi (atau minimal jangan Save dari jendela lama setelah agent mengedit — tutup tanpa save lalu buka lagi). Buka ulang file di Bizagi untuk melihat perubahan.
- Save dulu di Bizagi supaya file di disk terbaru sebelum agent membacanya.
- Setiap perubahan meninggalkan `<file>.bpm.bak`.
- Kalau Bizagi mengunci file, penulisan CLI gagal dengan aman dan file asli tetap utuh.

### Review: "benar" itu dari mana

- **Validasi mekanis** dari `validate` (aturan BPMN/XPDL yang di-hardcode): start/end, konektivitas, label gateway, referensi sub-process, endpoint message flow, posisi di lane.
- **Validasi semantik** dari agent yang membaca struktur dan memakai checklist `SKILL.md` (gateway berbentuk pertanyaan, nama task kata kerja + objek, lane sesuai PIC). Kebenaran domain spesifik bergantung pada dokumen proyek/percakapan — CLI tidak punya rule SOP organisasi.

### Batasan

- Membuat pool/lane baru belum didukung (rename, pindah node antar lane, dan mengisi sub-process sudah bisa); buat pool/lane baru di Bizagi.
- Geometri message flow disederhanakan jadi garis dua titik; Bizagi bisa merutekannya ulang saat diedit.
- Penempatan otomatis memakai layout alur sederhana (setelah node paling kanan; pindah baris jika lane/pool penuh) — rapikan dengan `move`.
- `add` hanya membuat gateway exclusive (`Route`); event menengah/boundary, collaborator, dan loop lanjutan belum didukung.

### Pengembangan

```bash
php -l scripts/bizagi.php
bash tests/smoke.sh
```

`tests/smoke.sh` menyalin `examples/sample.bpm` ke folder temp, menguji semua command, dan memastikan `validate` tetap 0 error. GitHub Actions menjalankan lint + smoke test di PHP 8.0, 8.3, dan 8.5 (`.github/workflows/ci.yml`).

### Lisensi

MIT — lihat [LICENSE](LICENSE).
