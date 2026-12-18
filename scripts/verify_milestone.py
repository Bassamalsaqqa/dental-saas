#!/usr/bin/env python3
"""Reconcile the frozen brief with WORK_PROGRAM. Never certify execution."""
import argparse
import hashlib
import json
import re
import subprocess
from collections import Counter
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
# Original attachment SHA-256 includes a final blank line omitted in Git.
SOURCE = "f0a7b45359897d384abe41ce36b7f68798f245a9f36a92188e1858117c5986c2"


def rows(register, header):
    if register.count(header) != 1:
        raise ValueError(f"Expected one table {header}")
    table = register.split(header)[1].strip().split("\n\n")[0].splitlines()
    for line in table[1:]:  # skip Markdown separator
        if not line.startswith("|") or not line.endswith("|"):
            raise ValueError(line)
        yield [cell.strip() for cell in line[1:-1].split("|")]


def reconcile(source, register):
    if SOURCE not in (hashlib.sha256(source).hexdigest(), hashlib.sha256(source + b"\n").hexdigest()):
        raise ValueError("Revision C bytes changed. Review the source before updating its pin.")
    brief = source.decode()
    expected = {
        "tasks": re.findall(r"^- \[ \] \*\*([A-Z]+-\d+) P\d", brief, re.M),
        "findings": re.findall(r"^\| (F\d+) \|", brief, re.M),
        "journeys": re.findall(r"^\| (J\d+) ", brief, re.M),
        "controls": re.findall(r"^### (C\d+) —", brief, re.M),
    }
    result = {key: {} for key in expected}

    def add(group, key, status, scope):
        if key in result[group] or not scope or status not in ("E", "S", "I", "H", "G"):
            raise ValueError(f"Duplicate or invalid {group} entry {key} {status}")
        result[group][key] = (status, scope)

    for _, e, s, i, gated, scope in rows(register, "|Area|E|S|I|H / G|Evidence or outstanding scope|"):
        for status, ids in (("E", e), ("S", s), ("I", i)):
            for key in ids.split():
                add("tasks", key, status, scope)
        if gated:
            status, *ids = gated.split()
            if status not in ("H", "G") or not ids:
                raise ValueError(gated)
            for key in ids:
                add("tasks", key, status, scope)
    for key, detail in rows(register, "|Finding|Disposition and evidence boundary|"):
        status, scope = detail.split(" · ", 1)
        add("findings", key, status, scope)
    for ids, status, references, scope in rows(register, "|IDs|State|Task anchors|Evidence boundary or gap|"):
        if not references or not set(references.split()) <= result["tasks"].keys():
            raise ValueError(f"Invalid task anchor for {ids}")
        for key in ids.split():
            add("journeys" if key.startswith("J") else "controls", key, status, references + " " + scope)
    for group, keys in expected.items():
        if len(keys) != dict(tasks=136, findings=27, journeys=40, controls=12)[group]:
            raise ValueError(f"Check source parser for {group}")
        delta = Counter(keys)
        delta.subtract(result[group].keys())
        if +delta or -delta:
            raise ValueError(f"{group} missing {+delta}, extra {-delta}")
    return result


def inventory():
    data = subprocess.check_output(["git", "ls-files", "--stage", "-z"], cwd=ROOT)
    for entry in data.rstrip(b"\0").split(b"\0"):
        meta, path = entry.split(b"\t", 1)
        mode, blob, stage = meta.decode().split()
        if stage != "0":
            raise ValueError("Unmerged index")
        path = path.decode(errors="surrogateescape")
        area = path.partition("/")[0] if "/" in path else "root"
        print(json.dumps(dict(path=path, mode=mode, index_blob=blob, area=area,
                              content_review="unassessed")))


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--files", action="store_true", help="emit index JSONL instead of coverage")
    parser.add_argument("--details", action="store_true", help="include every ID and its evidence boundary")
    args = parser.parse_args()
    if args.files:
        inventory()
    else:
        groups = reconcile((ROOT / "docs/DENTA_FINAL_MILESTONE.md").read_bytes(),
                           (ROOT / "docs/WORK_PROGRAM.md").read_text())
        for name, items in groups.items():
            print(name, len(items), dict(sorted(Counter(s for s, _ in items.values()).items())))
            if args.details:
                for identifier, (state, detail) in sorted(items.items()):
                    print(identifier, state, detail)
        print("Inventory only. No acceptance or release certification.")
