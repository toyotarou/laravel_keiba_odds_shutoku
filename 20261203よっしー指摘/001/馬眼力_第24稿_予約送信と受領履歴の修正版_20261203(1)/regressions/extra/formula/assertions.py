"""Check that warm and cold requests agree with the receipts that currently exist."""
import json
import sys
from pathlib import Path
rows = [json.loads(line) for line in Path(sys.argv[1]).read_text().splitlines()]
expected = {
    "original_receipt_conflicts": (5, 2), "correction_receipt_conflicts": (2, None),
    "matching_original": (5, 5), "matching_correction": (2, 2),
    "unrelated_peer": (5, 5), "different_response_hash": (5, 5),
}
if len(rows) != len(expected) or {r["case"] for r in rows} != set(expected):
    raise SystemExit("missing or duplicate case")
for row in rows:
    before, after = expected[row["case"]]
    if row["before"] != [before, before] or row["warm"] != [after, after] or row["fresh"] != [after, after] or row["published"] != [1,2,7]:
        raise SystemExit("history mismatch: " + str(row))
print("PASS 6 restored-receipt scenarios, daily and detail with warm and cold caches")
