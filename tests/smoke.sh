#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CLI=(php "$ROOT/scripts/bizagi.php")
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

cp "$ROOT/examples/sample.bpm" "$WORK/model.bpm"

"${CLI[@]}" list --dir "$WORK" >/dev/null
"${CLI[@]}" show "$WORK/model.bpm" --json >/dev/null
"${CLI[@]}" ascii "$WORK/model.bpm" >/dev/null

baseline="$("${CLI[@]}" validate "$WORK/model.bpm" --json)"
echo "$baseline" | grep -q '"errors": 0'
echo "$baseline" | grep -q '"warnings": 0'

"${CLI[@]}" add "$WORK/model.bpm" --type=task --name="Archive PO" --pool="Company" --lane="Manager" >/dev/null
"${CLI[@]}" rename "$WORK/model.bpm" "Archive PO" --name="Archive Approved PO" --description="Store the approved PO" >/dev/null
"${CLI[@]}" move "$WORK/model.bpm" "Archive Approved PO" --x=540 --y=330 >/dev/null
"${CLI[@]}" connect "$WORK/model.bpm" --from="Send PO to Vendor" --to="Archive Approved PO" >/dev/null
"${CLI[@]}" connect "$WORK/model.bpm" --from="Archive Approved PO" --to="Done" >/dev/null
"${CLI[@]}" disconnect "$WORK/model.bpm" --from="Archive Approved PO" --to="Done" >/dev/null
"${CLI[@]}" delete "$WORK/model.bpm" "Archive Approved PO" >/dev/null

"${CLI[@]}" add "$WORK/model.bpm" --type=gateway --name="Escalate?" --pool="Company" --lane="Manager" >/dev/null
"${CLI[@]}" add "$WORK/model.bpm" --type=subprocess --name="Sub flow" --pool="Main Process" >/dev/null
"${CLI[@]}" delete "$WORK/model.bpm" "Sub flow" >/dev/null

after="$("${CLI[@]}" validate "$WORK/model.bpm" --json)"
echo "$after" | grep -q '"errors": 0'
test -f "$WORK/model.bpm.bak"

echo "smoke tests passed"
