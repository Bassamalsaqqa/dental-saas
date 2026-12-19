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
STATES = {"OPEN", "INVESTIGATING", "READY", "IN_PROGRESS", "BLOCKED",
          "VERIFIED", "DEFERRED", "NOT_APPLICABLE"}


def validate_state(identifier, state, detail):
    if state not in STATES or not detail.strip():
        raise ValueError(f"Invalid disposition for {identifier}: {state}")
    if state not in {"VERIFIED", "NOT_APPLICABLE", "DEFERRED"}:
        return
    fields = [part.strip() for part in detail.split(" · ")]
    if len(fields) != 3 or not all(fields):
        raise ValueError(f"Missing decision evidence for {identifier}")
    reference, evidence, outcome = fields
    if state == "DEFERRED":
        if not re.fullmatch(r"Resume when \S.+", outcome):
            raise ValueError(f"Missing re-entry condition for {identifier}")
        # Only these entire tasks have a documented demand gate and deferral exit.
        if (reference == "Revision C §12.2" and identifier in {"ENG-05", "FIN-12"}
                or reference == "Revision C INV-06" and identifier == "INV-06"):
            return
        if not reference.startswith("Owner decision "):
            raise ValueError(f"Missing deferral authority for {identifier}")
        check_link(identifier, reference.removeprefix("Owner decision "), require_heading=True)
        return

    if (not re.fullmatch(r"[0-9a-f]{40}", reference)
            or subprocess.run(["git", "cat-file", "-t", reference], cwd=ROOT, capture_output=True).stdout != b"commit\n"):
        raise ValueError(f"Expected a source commit for {identifier}")
    rationale = re.fullmatch(r"Not applicable because \S.+", outcome)
    if (state == "NOT_APPLICABLE") != bool(rationale):
        raise ValueError(f"Applicability rationale does not match {identifier}")
    check_link(identifier, evidence)


def check_link(identifier, evidence, require_heading=False):
    link = re.fullmatch(r"\[[^]]+\]\(([\w./-]+\.md)(?:#([\w-]+))?\)", evidence)
    if not link or (require_heading and not link[2]):
        raise ValueError(f"Missing evidence link for {identifier}")
    path = (ROOT / "docs" / link[1]).resolve()
    if not path.is_relative_to(ROOT / "docs") or not path.is_file():
        raise ValueError(f"Missing evidence document for {identifier}")
    if link[2]:
        headings = re.findall(r"^#+ (.+)$", path.read_text(), re.M)
        if link[2] not in {re.sub(r"[^\w -]", "", h.lower()).replace(" ", "-") for h in headings}:
            raise ValueError(f"Missing evidence heading for {identifier}")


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

    def add(group, key, status, scope, references=""):
        if key in result[group]:
            raise ValueError(f"Duplicate {group} entry {key}")
        validate_state(key, status, scope)
        result[group][key] = (status, (references + " " + scope).strip())

    for area, ids, status, scope in rows(register, "|Area|Tasks|State|Evidence or outstanding scope|"):
        if not area or not ids:
            raise ValueError("Missing area or tasks")
        for key in ids.split():
            add("tasks", key, status, scope)
    for key, detail in rows(register, "|Finding|Disposition and evidence boundary|"):
        status, scope = detail.split(" · ", 1)
        add("findings", key, status, scope)
    for ids, status, references, scope in rows(register, "|IDs|State|Task anchors|Evidence boundary or gap|"):
        if not ids or not references or not set(references.split()) <= result["tasks"].keys():
            raise ValueError(f"Invalid task anchor for {ids}")
        for key in ids.split():
            add("journeys" if key.startswith("J") else "controls", key, status, scope, references)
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
        print("Only VERIFIED counts as complete. Evidence quality and release readiness require independent review.")
