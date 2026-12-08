"""Read saved WordPress EV tables into an offline, unapproved candidate.

Requires lxml. Does not execute embedded JavaScript, fetch URLs, publish data,
or infer missing points. Run with --check to avoid emitting private values.
Compatible with the exact-only mode of ev-reference-core.cjs.
"""
import argparse
import hashlib
import json
import re
from pathlib import Path
from lxml import html

def single(items, name):
    if len(items) != 1:
        raise ValueError(f"{name}: expected exactly one, got {len(items)}")
    return items[0]

def text(node):
    return " ".join(node.text_content().split())

def number(value, unit, signed=False):
    sign = r"[+−-]?" if signed else ""
    if not re.fullmatch(sign + r"(?:[0-9]+|[0-9]{1,3}(?:,[0-9]{3})+)" + unit, value):
        raise ValueError("Invalid table number")
    n = int(value[:-len(unit)].replace(",", "").replace("−", "-"))
    if abs(n) > 2**53 - 1:
        raise ValueError("Table number out of range")
    return n

def extract(source, *, table_id, panel_id, scenario_id, expected_machine_url):
    """Read a saved HTML snapshot; explicit IDs and machine URL are required."""
    doc = html.fromstring(source, parser=html.HTMLParser(encoding="utf-8", no_network=True))
    canonical = single(doc.xpath("//link[@rel='canonical']/@href"), "canonical")
    if canonical != expected_machine_url:
        raise ValueError("Wrong machine URL")
    panel = single(doc.xpath("//*[@id=$id]", id=panel_id), "calculator")
    table = single(doc.xpath("//*[@id=$id]", id=table_id), "published table group")
    select = single(panel.xpath(".//select[@id=$id]", id=scenario_id), "scenario selector")
    options = [(o.get("value"), text(o)) for o in select.xpath("./option")]
    if not options or any(not k or not label for k, label in options):
        raise ValueError("Missing scenario option")
    if len({k for k, _ in options}) != len(options) or len({v for _, v in options}) != len(options):
        raise ValueError("Duplicate scenario option")
    # This adapter intentionally handles only the documented saved-page schema:
    # data-counter G and a declared 50/50 baseline. Do not assume those for other pages.
    if not any(text(n).startswith("5枚等価の参考値です。") for n in panel.xpath("./p")):
        raise ValueError("Missing declared exchange basis")
    revision = "sha256:" + hashlib.sha256(source).hexdigest()
    blocks = table.xpath("./details")
    labels = [text(single(b.xpath("./summary"), "summary")) for b in blocks]
    if labels != [v for _, v in options]:
        raise ValueError("Calculator and published table conditions differ")
    dataset = []
    for (key, label), block in zip(options, blocks):
        note = text(single(block.xpath("./p"), "condition note"))
        if "データカウンターG" not in note or not note.startswith("条件："):
            raise ValueError("Unrecognized counter or missing condition")
        t = single(block.xpath(".//table"), "scenario table")
        headers = [text(h) for h in t.xpath("./thead/tr/th")]
        if headers != ["開始G数", "期待収支", "判断"]:
            raise ValueError("Unrecognized table columns")
        points = []
        for tr in t.xpath("./tbody/tr"):
            cells = tr.xpath("./th|./td")
            if len(cells) != 3 or not text(cells[2]):
                raise ValueError("Incomplete table row")
            g = number(text(cells[0]), "G")
            yen = number(text(cells[1]), "円", signed=True)
            points.append({"games": g, "evYen": yen, "publishedRating": text(cells[2])})
        if not points or any(a["games"] >= b["games"] for a, b in zip(points, points[1:])):
            raise ValueError("Empty, duplicate or unordered games")
        dataset.append({"conditionId": key, "label": label, "conditionNote": note,
                        "exchangeBasis": "50/50", "counterType": "data_counter",
                        "sourceRevision": revision, "policy": "exact_only", "points": points})
    return {"schema": 1, "status": "unapproved_snapshot", "machineUrl": canonical,
            "sourceRevision": revision, "dataset": dataset}

def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("source", type=Path)
    p.add_argument("--table-id", required=True)
    p.add_argument("--panel-id", required=True)
    p.add_argument("--scenario-id", required=True)
    p.add_argument("--machine-url", required=True)
    p.add_argument("--check", action="store_true", help="Only report counts, not source values")
    args = p.parse_args()
    data = extract(args.source.read_bytes(), table_id=args.table_id, panel_id=args.panel_id,
                   scenario_id=args.scenario_id, expected_machine_url=args.machine_url)
    if args.check:
        data = {"status": data["status"], "conditions": len(data["dataset"]),
                "points": sum(len(r["points"]) for r in data["dataset"])}
    print(json.dumps(data, ensure_ascii=False))

if __name__ == "__main__":
    main()
