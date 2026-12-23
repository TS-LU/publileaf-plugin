#!/usr/bin/env python3
"""Fail when PHPCS or Plugin Check report more findings than the recorded baseline.

Usage: quality-gate.py phpcs|plugin-check REPORT [--update]

The baseline counts findings per file, severity and code, so existing debt does
not block work but any additional finding does. Run with --update after fixing
findings, and review the diff: counts should only go down.
"""
import collections
import csv
import json
import pathlib
import sys

ROOT = pathlib.Path(__file__).resolve().parent.parent


def phpcs(text):
    for name, data in json.loads(text)["files"].items():
        path = pathlib.Path(name)
        if path.is_absolute():
            path = path.relative_to(ROOT)
        for message in data["messages"]:
            yield f"{path.as_posix()} {message['type']} {message['source']}"


def plugin_check(text):
    """Parse the CSV output of `wp plugin check`, which has one block per file."""
    path = None
    for line in text.splitlines():
        if line.startswith("FILE: "):
            # Plugin Check prints installed paths; keep them relative to the plugin.
            path = line[6:].strip().split("wp-content/plugins/publileaf/")[-1]
            continue
        row = next(csv.reader([line]), [])
        if len(row) > 3 and row[0] != "line":
            yield f"{path} {row[2]} {row[3]}"


def main():
    args = [a for a in sys.argv[1:] if a != "--update"]
    if len(args) != 2 or args[0] not in ("phpcs", "plugin-check"):
        sys.exit(__doc__)
    kind, report = args
    text = pathlib.Path(report).read_text(encoding="utf-8")
    parse = phpcs if kind == "phpcs" else plugin_check
    found = collections.Counter(parse(text))
    baseline_file = ROOT / "tests" / "quality" / f"{kind}-baseline.json"

    if "--update" in sys.argv:
        baseline_file.write_text(json.dumps(dict(sorted(found.items())), indent=2) + "\n", encoding="utf-8")
        print(f"{kind}: recorded {sum(found.values())} findings in {baseline_file.relative_to(ROOT)}")
        return

    baseline = json.loads(baseline_file.read_text(encoding="utf-8"))
    new = {key: (baseline.get(key, 0), count) for key, count in found.items() if count > baseline.get(key, 0)}
    for key, (before, now) in sorted(new.items()):
        print(f"NEW {key}: {before} -> {now}")
    if new:
        sys.exit(f"{kind}: new findings compared with the baseline")
    print(f"{kind}: PASS, {sum(found.values())} known findings, baseline {sum(baseline.values())}")


if __name__ == "__main__":
    main()
