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

# Token-saving filters
laneout="$("${CLI[@]}" ascii "$WORK/model.bpm" --pool="Company" --lane="Manager" --no-flows --no-empty)"
echo "$laneout" | grep -q "Send PO to Vendor"
if echo "$laneout" | grep -q "Create Purchase Request"; then
  echo "lane filter leaked another lane" >&2
  exit 1
fi
"${CLI[@]}" show "$WORK/model.bpm" --pool="Company" --no-empty --json >/dev/null
"${CLI[@]}" validate "$WORK/model.bpm" --summary | grep -q "0 error(s)"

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

# Sub-process with contents (ActivitySet)
"${CLI[@]}" add "$WORK/model.bpm" --type=subprocess --name="Sub flow" --pool="Company" --lane="Manager" >/dev/null
"${CLI[@]}" add "$WORK/model.bpm" --type=start --pool="Company" --subprocess="Sub flow" --id="11111111-1111-4111-8111-111111111111" >/dev/null
subout="$("${CLI[@]}" add "$WORK/model.bpm" --type=task --name="Sub step" --pool="Company" --subprocess="Sub flow" --json)"
echo "$subout" | grep -q '"subprocess": "Sub flow"'
"${CLI[@]}" add "$WORK/model.bpm" --type=end --pool="Company" --subprocess="Sub flow" --id="22222222-2222-4222-8222-222222222222" >/dev/null
"${CLI[@]}" connect "$WORK/model.bpm" --from="11111111-1111-4111-8111-111111111111" --to="Sub step" >/dev/null
"${CLI[@]}" connect "$WORK/model.bpm" --from="Sub step" --to="22222222-2222-4222-8222-222222222222" >/dev/null
"${CLI[@]}" delete "$WORK/model.bpm" "Sub flow" >/dev/null

# Message flows (activity <-> pool)
"${CLI[@]}" message-connect "$WORK/model.bpm" --from="Send PO to Vendor" --to="pool:Main Process" --label="PO" >/dev/null
"${CLI[@]}" message-rename "$WORK/model.bpm" "PO" --name="Purchase Order" >/dev/null
"${CLI[@]}" message-disconnect "$WORK/model.bpm" --from="Send PO to Vendor" --to="pool:Main Process" >/dev/null

# Renaming pool and lane, moving a node updates flows
"${CLI[@]}" rename-lane "$WORK/model.bpm" "Manager" --pool="Company" --name="Approver" >/dev/null
"${CLI[@]}" rename-pool "$WORK/model.bpm" "Main Process" --name="External" >/dev/null
moved="$("${CLI[@]}" move "$WORK/model.bpm" "Send PO to Vendor" --x=540 --y=330 --json)"
echo "$moved" | grep -q '"updated_flows": 2'

after="$("${CLI[@]}" validate "$WORK/model.bpm" --json)"
echo "$after" | grep -q '"errors": 0'
test -f "$WORK/model.bpm.bak"

showout="$("${CLI[@]}" show "$WORK/model.bpm" --json)"
echo "$showout" | grep -q '"name": "Approver"'
echo "$showout" | grep -q '"name": "External"'

echo "smoke tests passed"
