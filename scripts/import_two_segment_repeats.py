"""Repeat coordinates (Coord 1, Coord 2) for the Two-segment page (Jim 2026-11-11 2:43 PM, D-94).

Reads Jim's four "_repeats_6bp" workbooks (columns Start, End, Size, Coord1, Coord2, Repeat, Diff1, Diff2) from the
gitignored packet (junction coordinates are unpublished and this repo is public) and writes a gitignored SQL file that
replaces every row of `two_segment_repeat` (create the table first with sql/two_segment_repeat.sql):

    python scripts/import_two_segment_repeats.py --cj CJs.xlsx --trsl TRSL.xlsx --nj NJ_TABLE.xlsx [--nj SMALL.xlsx]
        --out OUT.sql

Rows with no repeat (Jim's blank cells: repeats under 6 nt he has not found yet) are skipped. Diff 1 and Diff 2 are not
stored: the page computes them from Coord 1 / Coord 2 and the deletion (Diff 1 = Coord 1 - Start,
Diff 2 = Coord 2 - End - 1), as in Jim's formulas. His small-NJ workbook computes Diff 1 as Coord 2 - End, so the
script reports rows where his Diff 1 differs instead of copying it.
"""
from __future__ import annotations

import argparse
from pathlib import Path

import openpyxl

HEADER = ["Start", "End", "Size", "Coord1", "Coord2", "Repeat", "Diff1", "Diff2"]


def sql_str(value: str) -> str:
    return "'" + value.replace("\\", "\\\\").replace("'", "''") + "'"


def read_book(path: Path) -> list[tuple[int, int, int, int, str]]:
    sheet = openpyxl.load_workbook(path, data_only=True, read_only=True).worksheets[0]
    rows = sheet.iter_rows(values_only=True)
    head = [str(c).strip() if c is not None else "" for c in next(rows)][: len(HEADER)]
    if head != HEADER:
        raise SystemExit(f"{path.name}: expected columns {HEADER}, got {head}")
    out = []
    for row in rows:
        start, end, size, c1, c2, rep, d1, d2 = (list(row) + [None] * 8)[:8]
        if start is None:
            continue
        start, end, size = int(start), int(end), int(size)
        if end - start + 1 != size:
            raise SystemExit(f"{path.name}: size {size} != end - start + 1 for {start}-{end}")
        if c1 is None or c2 is None or not rep:
            continue
        c1, c2 = int(c1), int(c2)
        rep = str(rep).strip().upper().replace("U", "T")
        if d1 is not None and int(d1) != c1 - start:
            print(f"  note {path.name} {start}-{end}: Diff1 in workbook {d1}, Coord1 - Start = {c1 - start}")
        if d2 is not None and int(d2) != c2 - end - 1:
            print(f"  note {path.name} {start}-{end}: Diff2 in workbook {d2}, Coord2 - End - 1 = {c2 - end - 1}")
        out.append((start, end, c1, c2, rep))
    return out


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--cj", type=Path, action="append", default=[], help="canonical junctions workbook")
    parser.add_argument("--trsl", type=Path, action="append", default=[], help="TRS-L dependent workbook")
    parser.add_argument("--nj", type=Path, action="append", default=[], help="NJ workbook (repeatable)")
    parser.add_argument("--out", type=Path, required=True, help="SQL file to write (keep it out of git)")
    args = parser.parse_args()

    lines = [
        "-- Repeat coordinates for the Two-segment page (D-94). Unpublished: keep out of git.",
        "SET NAMES utf8mb4;",
        "DELETE FROM `two_segment_repeat`;",
    ]
    seen: dict[tuple[str, int, int], str] = {}
    counts = {}
    for kind, paths in (("CJ", args.cj), ("TL", args.trsl), ("NJ", args.nj)):
        for path in paths:
            for start, end, c1, c2, rep in read_book(path):
                key = (kind, start, end)
                if key in seen:
                    raise SystemExit(f"{path.name}: {kind} {start}-{end} already read from {seen[key]}")
                seen[key] = path.name
                lines.append(
                    "INSERT INTO `two_segment_repeat` "
                    "(`junction_kind`,`coord_left`,`coord_right`,`coord1`,`coord2`,`repeat_seq`,`source`) "
                    f"VALUES ('{kind}',{start},{end},{c1},{c2},{sql_str(rep)},{sql_str(path.name)});"
                )
                counts[kind] = counts.get(kind, 0) + 1
    args.out.write_text("\n".join(lines) + "\n", encoding="utf-8")
    print(f"wrote {args.out}: " + ", ".join(f"{k} {n}" for k, n in counts.items()))


if __name__ == "__main__":
    main()
