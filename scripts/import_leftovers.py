"""Leftover reads for the Leftovers page (D-98, D-101).

Headerless CSV columns: sample, sequence, offset, overlap, and an optional
beyond-repeat value. The same sample, offset, overlap, and beyond value is
written once. Overlap past the repeat is not split; the page labels it as the
repeat length plus.

The group code, end, repeat length, catalog size, catalog tag, and source
byte count are arguments or columns in a map file. That map stays out of git.
This script does not name lab files and does not choose a tag from a size.

A verified zero is a zero-byte source whose transferred size is also zero.
A missing, short, malformed, or whitespace-only file is not a zero. Output
stays out of git except under _incoming/. The SQL replaces rows in the junction tables. It does not create those
tables and does not replace leftover_read.

    python scripts/import_leftovers.py --csv PATH --group GROUP --end right --repeat-len N --nj-size N --coord-tag TAG --source-bytes N --out OUT.sql
    python scripts/import_leftovers.py --map MAP.csv --out OUT.sql

MAP.csv columns: csv, group, end, repeat_len, nj_size, coord_tag, source_bytes.
Paths in csv are relative to the map file.
"""
from __future__ import annotations

import argparse
import csv
import hashlib
import re
import sys
from pathlib import Path

REPO = Path(__file__).resolve().parents[1]


def sql_str(value: str) -> str:
    return "'" + value.replace("\\", "\\\\").replace("'", "''") + "'"


def parse_int(text: str, path: Path, line_no: int, column: str) -> int:
    raw = text.strip()
    if raw == "" or raw[0] == "-" or not raw.isdigit():
        raise SystemExit(f"{path.name}:{line_no}: {column} is not a whole number")
    return int(raw)


def classify_input(path: Path, source_bytes: int) -> str:
    """Return 'zero' or 'rows'. Blank and mismatched files are errors."""
    if not path.is_file():
        raise SystemExit(f"missing {path.name}")
    transferred = path.stat().st_size
    if int(source_bytes) != transferred:
        raise SystemExit(f"{path.name}: source size does not match the transferred file")
    if transferred == 0:
        return "zero"
    if path.read_bytes().strip() == b"":
        raise SystemExit(f"{path.name}: blank input is not a verified zero")
    return "rows"


def exact_label(value: str, label: str, allow_empty: bool = False) -> str:
    """Keep the caller's characters. Reject surrounding whitespace instead of trimming it away."""
    text = "" if value is None else str(value)
    if text != text.strip():
        raise SystemExit(f"{label} must not include surrounding whitespace")
    if text == "" and not allow_empty:
        raise SystemExit(f"{label} is required")
    return text


def read_csv(path: Path, group: str, end: str, repeat_len: int, nj_size: int, coord_tag: str) -> tuple[list[dict], dict]:
    """Return deduped rows and a count summary. Sequences are not printed."""
    stats = {"read": 0, "unique": 0, "duplicate": 0, "beyond": 0, "seq_conflict": 0}
    seen: dict[tuple, dict] = {}
    with path.open(newline="", encoding="utf-8-sig") as fh:
        try:
            parsed = list(enumerate(csv.reader(fh, strict=True), start=1))
        except csv.Error as exc:
            raise SystemExit(f"{path.name}: malformed CSV ({exc})") from exc
    for line_no, row in parsed:
        if not row or not any(cell.strip() for cell in row):
            continue
        if len(row) not in (4, 5):
            raise SystemExit(f"{path.name}:{line_no}: need four or five fields")
        sample = row[0].strip()
        sequence = row[1].strip()
        if sample == "" or sequence == "":
            raise SystemExit(f"{path.name}:{line_no}: sample and sequence are required")
        offset = parse_int(row[2], path, line_no, "offset")
        overlap = parse_int(row[3], path, line_no, "overlap")
        beyond = 0
        if len(row) == 5 and row[4].strip() != "":
            beyond = parse_int(row[4], path, line_no, "beyond")
        stats["read"] += 1
        if beyond > 0:
            stats["beyond"] += 1
        key = (nj_size, coord_tag, group, end, sample, offset, overlap, beyond)
        item = {
            "group": group,
            "end": end,
            "sample": sample,
            "sequence": sequence,
            "offset": offset,
            "overlap": overlap,
            "beyond": beyond,
            "repeat_len": repeat_len,
            "source": path.name,
            "nj_size": nj_size,
            "coord_tag": coord_tag,
        }
        if key in seen:
            stats["duplicate"] += 1
            if seen[key]["sequence"] != sequence:
                stats["seq_conflict"] += 1
            continue
        seen[key] = item
    stats["unique"] = len(seen)
    if stats["unique"] == 0:
        raise SystemExit(f"{path.name}: no data rows; existing rows were not changed")
    return list(seen.values()), stats


def refuse_public_path(path: Path) -> None:
    resolved = path.resolve()
    try:
        rel = resolved.relative_to(REPO)
    except ValueError:
        return
    rel_text = str(rel).replace("\\", "/")
    if not rel_text.startswith("_incoming/"):
        raise SystemExit(
            f"refusing to write leftover rows at {rel_text}; put the SQL file under _incoming/"
        )


def parse_job(row: dict, line_no: int, label: str) -> tuple[str, str, int, int, str, int]:
    group = exact_label("" if row.get("group") is None else str(row.get("group")), f"{label}:{line_no}: group")
    end = (row.get("end") or "").strip()
    raw_len = (row.get("repeat_len") or "").strip()
    raw_size = (row.get("nj_size") or "").strip()
    if row.get("coord_tag") is None:
        raise SystemExit(f"{label}:{line_no}: group and coord_tag are required")
    tag = exact_label(str(row.get("coord_tag")), f"{label}:{line_no}: coord_tag", allow_empty=True)
    raw_bytes = (row.get("source_bytes") or "").strip()
    if end not in ("right", "left"):
        raise SystemExit(f"{label}:{line_no}: end must be right or left")
    if raw_len == "" or not raw_len.isdigit() or int(raw_len) < 1:
        raise SystemExit(f"{label}:{line_no}: repeat_len must be a positive whole number")
    if raw_size == "" or not raw_size.isdigit():
        raise SystemExit(f"{label}:{line_no}: nj_size must be a whole number")
    if raw_bytes == "" or not raw_bytes.isdigit():
        raise SystemExit(f"{label}:{line_no}: source_bytes must be a whole number")
    return group, end, int(raw_len), int(raw_size), tag, int(raw_bytes)


def read_map(path: Path) -> list[dict]:
    """Map columns include the catalog key and the source byte count."""
    if not path.is_file():
        raise SystemExit(f"missing map {path}")
    jobs = []
    needed = ["csv", "group", "end", "repeat_len", "nj_size", "coord_tag", "source_bytes"]
    with path.open(newline="", encoding="utf-8-sig") as fh:
        reader = csv.DictReader(fh)
        fields = [name.strip() for name in (reader.fieldnames or [])]
        if fields != needed:
            raise SystemExit(f"{path.name}: columns must be {', '.join(needed)}")
        for line_no, row in enumerate(reader, start=2):
            if row is None or not any((row.get(name) or "").strip() for name in needed):
                continue
            rel = (row.get("csv") or "").strip()
            if rel == "":
                raise SystemExit(f"{path.name}:{line_no}: csv is required")
            group, end, repeat_len, nj_size, tag, source_bytes = parse_job(row, line_no, path.name)
            csv_path = Path(rel)
            if not csv_path.is_absolute():
                csv_path = path.parent / csv_path
            jobs.append({
                "path": csv_path,
                "group": group,
                "end": end,
                "repeat_len": repeat_len,
                "nj_size": nj_size,
                "coord_tag": tag,
                "source_bytes": source_bytes,
            })
    if not jobs:
        raise SystemExit(f"{path.name}: no rows; existing data was not changed")
    return jobs


def insert_values(row: dict) -> str:
    return ",".join(
        [
            "@load_token",
            str(int(row["nj_size"])),
            sql_str(row["coord_tag"]),
            sql_str(row["group"]),
            sql_str(row["end"]),
            sql_str(row["sample"]),
            sql_str(row["sequence"]),
            str(row["offset"]),
            str(row["overlap"]),
            str(row["beyond"]),
            str(row["repeat_len"]),
            sql_str(row["source"]),
        ]
    )


def scope_text(nj_size: int, coord_tag: str, group: str, end: str) -> str:
    return str(int(nj_size)) + "\t" + coord_tag + "\t" + group + "\t" + end


def scope_lock(text: str) -> str:
    return "lo-" + hashlib.sha256(text.encode("utf-8")).hexdigest()[:32]


def scope_where(nj_size: int, coord_tag: str, group: str, end: str) -> str:
    """Exact identity. A case or trailing-space difference is a different scope."""
    return (
        "`nj_size`=" + str(int(nj_size))
        + " AND `coord_tag` COLLATE utf8mb4_bin = " + sql_str(coord_tag)
        + " AND `group_code` COLLATE utf8mb4_bin = " + sql_str(group)
        + " AND `end_side` COLLATE utf8mb4_bin = " + sql_str(end)
    )


def build_sql(rows: list[dict], zeros: list[dict]) -> str:
    """Replace one scope and its registry row together.

    The script does not modify leftover_read. It only reads that table to
    refuse a first load while a legacy batch is still waiting for backfill.
    The work runs in one anonymous block so a failed check rolls back even when
    the client continues after the error. It does not create a stored routine.
    """
    if not rows and not zeros:
        raise SystemExit("no rows; existing data was not changed")
    scopes: list[str] = []
    seen_scopes: dict[str, dict] = {}
    scope_counts: dict[str, int] = {}
    pairs: dict[tuple, None] = {}
    groups: dict[str, None] = {}
    for row in rows:
        text = scope_text(row["nj_size"], row["coord_tag"], row["group"], row["end"])
        scope_counts[text] = scope_counts.get(text, 0) + 1
        pairs[(int(row["nj_size"]), row["coord_tag"])] = None
        groups[row["group"]] = None
        if text not in seen_scopes:
            seen_scopes[text] = row
            scopes.append(text)
    zero_scopes: list[dict] = []
    for item in zeros:
        text = scope_text(item["nj_size"], item["coord_tag"], item["group"], item["end"])
        if text in seen_scopes:
            raise SystemExit("duplicate scope")
        seen_scopes[text] = item
        zero_scopes.append(item)
        pairs[(int(item["nj_size"]), item["coord_tag"])] = None
        groups[item["group"]] = None
    lock_names = [scope_lock(text) for text in sorted(seen_scopes)]
    lines = [
        "SET @load_token = REPLACE(UUID(), '-', '');",
        "SET @maint_lock = GET_LOCK(CONCAT('sarsnt_leftover_maint_', DATABASE()), 8);",
        "IF NOT (@maint_lock <=> 1) THEN",
        "  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'leftover maintenance is busy';",
        "END IF;",
    ]
    for index, name in enumerate(lock_names):
        lines.append("SELECT GET_LOCK(" + sql_str(name) + ", 2) INTO @lk_" + str(index) + ";")
    if lock_names:
        lines.append("SET @locks_ok = (" + " AND ".join("@lk_" + str(index) + " = 1" for index in range(len(lock_names))) + ");")
    else:
        lines.append("SET @locks_ok = 0;")
    lines.append("START TRANSACTION;")
    lines.append("SET @legacy_block = 0;")
    lines.append(
        "SET @legacy_table = (SELECT COUNT(*) FROM information_schema.tables"
        + " WHERE table_schema = DATABASE() AND table_name = 'leftover_read');"
    )
    lines.append("IF @legacy_table = 1 THEN")
    lines.append("  SET @legacy_sql = 'SELECT COUNT(*) INTO @legacy_rows FROM `leftover_read`';")
    lines.append("  PREPARE leftover_legacy_count FROM @legacy_sql;")
    lines.append("  EXECUTE leftover_legacy_count;")
    lines.append("  DEALLOCATE PREPARE leftover_legacy_count;")
    lines.append("  SET @file_rows = (SELECT COUNT(*) FROM `leftover_file`);")
    lines.append("  IF @legacy_rows > 0 AND @file_rows = 0 THEN")
    lines.append("    SET @legacy_block = 1;")
    lines.append("  END IF;")
    lines.append("END IF;")
    cols = "`load_token`,`nj_size`,`coord_tag`,`group_code`,`end_side`,`sample_name`,`read_seq`,`offset_nt`,`overlap_nt`,`beyond_nt`,`repeat_len`,`source_file`"
    for row in rows:
        lines.append("INSERT INTO `leftover_detail_load` (" + cols + ") VALUES (" + insert_values(row) + ");")
    lines.append("SET @loaded = (SELECT COUNT(*) FROM `leftover_detail_load` WHERE `load_token`=@load_token);")
    lines.append("SET @expect = " + str(len(rows)) + ";")
    if scopes:
        listed = ", ".join(sql_str(text) for text in scopes)
        lines.append(
            "SET @bad = (SELECT COUNT(*) FROM `leftover_detail_load` WHERE `load_token`=@load_token"
            + " AND CONCAT(`nj_size`, CHAR(9), `coord_tag`, CHAR(9), `group_code`, CHAR(9), `end_side`) COLLATE utf8mb4_bin NOT IN ("
            + listed
            + "));"
        )
    else:
        lines.append("SET @bad = 0;")
    catalog_checks = []
    for size, tag in sorted(pairs):
        catalog_checks.append(
            "(SELECT COUNT(*) FROM `vcf_snv_nj_catalog` WHERE `nj_size`="
            + str(int(size))
            + " AND `coord_tag` COLLATE utf8mb4_bin = "
            + sql_str(tag)
            + ") = 1"
        )
    group_checks = [
        "(SELECT COUNT(*) FROM `vcf_snv_group` WHERE `code` COLLATE utf8mb4_bin = " + sql_str(code) + ") = 1"
        for code in sorted(groups)
    ]
    lines.append("SET @catalog_ok = (" + " AND ".join(catalog_checks) + ");")
    lines.append("SET @groups_ok = (" + " AND ".join(group_checks) + ");")
    lines.append("SET @leftover_ok = (@locks_ok = 1 AND @loaded = @expect AND @bad = 0 AND @catalog_ok = 1 AND @groups_ok = 1 AND @legacy_block = 0);")
    lines.append("SET @leftover_staged_checked = @loaded;")
    detail_cols = "`nj_size`,`coord_tag`,`group_code`,`end_side`,`sample_name`,`read_seq`,`offset_nt`,`overlap_nt`,`beyond_nt`,`repeat_len`,`source_file`"
    for text in scopes:
        row = seen_scopes[text]
        where = scope_where(row["nj_size"], row["coord_tag"], row["group"], row["end"])
        expected = str(scope_counts[text])
        staged = "(SELECT COUNT(*) FROM `leftover_detail_load` WHERE `load_token`=@load_token AND " + where + ") = " + expected
        lines.append("DELETE FROM `leftover_detail` WHERE " + where + " AND @leftover_ok = 1 AND " + staged + ";")
        lines.append(
            "INSERT INTO `leftover_detail` (" + detail_cols + ") SELECT "
            + detail_cols
            + " FROM `leftover_detail_load` WHERE `load_token`=@load_token AND "
            + where
            + " AND @leftover_ok = 1 AND " + staged + ";"
        )
        lines.append("DELETE FROM `leftover_file` WHERE " + where + " AND @leftover_ok = 1 AND " + staged + ";")
        lines.append(
            "INSERT INTO `leftover_file` (`nj_size`,`coord_tag`,`group_code`,`end_side`,`status`,`review_status`,`source_bytes`,`row_count`,`source_file`) "
            + "SELECT `nj_size`,`coord_tag`,`group_code`,`end_side`,'loaded','',"
            + str(int(row["source_bytes"]))
            + ", COUNT(*), MAX(`source_file`) FROM `leftover_detail_load` WHERE `load_token`=@load_token AND "
            + where
            + " AND @leftover_ok = 1 GROUP BY `nj_size`,`coord_tag`,`group_code`,`end_side` "
            + "ON DUPLICATE KEY UPDATE `status`='loaded', `review_status`='', `source_bytes`="
            + str(int(row["source_bytes"]))
            + ", `row_count`=VALUES(`row_count`), `source_file`=VALUES(`source_file`), `loaded_at`=CURRENT_TIMESTAMP;"
        )
        lines.append(
            "SET @leftover_ok = IF(@leftover_ok = 1 AND (SELECT COUNT(*) FROM `leftover_detail` WHERE "
            + where + " AND `source_file` COLLATE utf8mb4_bin = " + sql_str(row["source"]) + ") = " + expected
            + " AND (SELECT COUNT(*) FROM `leftover_file` WHERE " + where
            + " AND `row_count` = " + expected
            + " AND `source_bytes` = " + str(int(row["source_bytes"]))
            + " AND `source_file` COLLATE utf8mb4_bin = " + sql_str(row["source"])
            + " AND `status` = 'loaded' AND `review_status` = '') = 1, 1, 0);"
        )
    for item in zero_scopes:
        where = scope_where(item["nj_size"], item["coord_tag"], item["group"], item["end"])
        lines.append(
            "INSERT INTO `leftover_file` (`nj_size`,`coord_tag`,`group_code`,`end_side`,`status`,`review_status`,`source_bytes`,`row_count`,`source_file`) "
            + "SELECT " + str(int(item["nj_size"])) + ", " + sql_str(item["coord_tag"]) + ", "
            + sql_str(item["group"]) + ", " + sql_str(item["end"])
            + ", 'confirmed_zero', '', 0, 0, " + sql_str(item["source"])
            + " FROM DUAL WHERE @leftover_ok = 1 AND (SELECT COUNT(*) FROM `leftover_detail` WHERE " + where + ") = 0"
            + " AND IFNULL((SELECT `status` FROM `leftover_file` WHERE " + where + "), '') <> 'loaded'"
            + " ON DUPLICATE KEY UPDATE `status`='confirmed_zero', `review_status`='', `source_bytes`=0, `row_count`=0, `source_file`=VALUES(`source_file`), `loaded_at`=CURRENT_TIMESTAMP;"
        )
        lines.append(
            "UPDATE `leftover_file` SET `review_status`='populated_to_zero' WHERE " + where
            + " AND @leftover_ok = 1 AND ((SELECT COUNT(*) FROM `leftover_detail` WHERE " + where + ") > 0 OR `status` = 'loaded');"
        )
        lines.append(
            "SET @leftover_ok = IF(@leftover_ok = 1 AND ("
            + "((SELECT `status` FROM `leftover_file` WHERE " + where + ") = 'confirmed_zero'"
            + " AND (SELECT `source_bytes` FROM `leftover_file` WHERE " + where + ") = 0"
            + " AND (SELECT `source_file` FROM `leftover_file` WHERE " + where + ") COLLATE utf8mb4_bin = " + sql_str(item["source"])
            + " AND (SELECT COUNT(*) FROM `leftover_detail` WHERE " + where + ") = 0"
            + " AND (SELECT `row_count` FROM `leftover_file` WHERE " + where + ") = 0)"
            + " OR ((SELECT `status` FROM `leftover_file` WHERE " + where + ") = 'loaded'"
            + " AND (SELECT `review_status` FROM `leftover_file` WHERE " + where + ") = 'populated_to_zero'"
            + " AND (SELECT COUNT(*) FROM `leftover_detail` WHERE " + where + ") > 0"
            + " AND (SELECT `row_count` FROM `leftover_file` WHERE " + where + ") = (SELECT COUNT(*) FROM `leftover_detail` WHERE " + where + "))), 1, 0);"
        )
    lines.append("DELETE FROM `leftover_detail_load` WHERE `load_token`=@load_token;")
    lines.append("IF @leftover_ok <> 1 THEN")
    lines.append("  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'leftover load refused';")
    lines.append("END IF;")
    lines.append("COMMIT;")
    lines.append("DO RELEASE_LOCK(CONCAT('sarsnt_leftover_maint_', DATABASE()));")
    for name in lock_names:
        lines.append("DO RELEASE_LOCK(" + sql_str(name) + ");")
    releases = [
        "    IF @@in_transaction = 1 THEN",
        "      ROLLBACK;",
        "    END IF;",
        "    DO RELEASE_LOCK(CONCAT('sarsnt_leftover_maint_', DATABASE()));",
    ]
    for name in lock_names:
        releases.append("    DO RELEASE_LOCK(" + sql_str(name) + ");")
    releases.append("    RESIGNAL;")
    text = "\n".join([
        "-- Leftover reads. Unpublished: keep this file out of git.",
        "-- The load is one anonymous block. A failed check rolls back inside that block.",
        "SET NAMES utf8mb4;",
        "SET SESSION lock_wait_timeout = 8;",
        "DELIMITER $$",
        "BEGIN NOT ATOMIC",
        "  DECLARE EXIT HANDLER FOR SQLEXCEPTION",
        "  BEGIN",
        "\n".join(releases),
        "  END;",
        "\n".join(lines),
        "END$$",
        "DELIMITER ;",
        "",
    ])
    if re.search(r"\b(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE)\b[^;]*\bleftover_read\b", text, re.I):
        raise SystemExit("refusing SQL that changes the legacy table")
    return text



def write_sql(path: Path, text: str) -> None:
    """Write the finished script, then replace the destination. A crash keeps the previous file."""
    refuse_public_path(path)
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_name(path.name + ".tmp")
    tmp.write_text(text, encoding="utf-8")
    tmp.replace(path)


def collect(jobs: list[dict]) -> tuple[list[dict], list[dict], list[tuple]]:
    rows: dict[tuple, dict] = {}
    zeros = []
    summaries = []
    seen_jobs = set()
    for job in jobs:
        scope = (int(job["nj_size"]), str(job["coord_tag"]), job["group"], job["end"])
        if scope in seen_jobs:
            raise SystemExit("duplicate scope")
        seen_jobs.add(scope)
        kind = classify_input(job["path"], int(job["source_bytes"]))
        if kind == "zero":
            zeros.append({
                "group": job["group"],
                "end": job["end"],
                "nj_size": int(job["nj_size"]),
                "coord_tag": job["coord_tag"],
                "source": job["path"].name,
                "source_bytes": 0,
            })
            summaries.append((job["group"], job["end"], job["path"].name, {"read": 0, "unique": 0, "duplicate": 0, "beyond": 0, "seq_conflict": 0}))
            continue
        parsed, stats = read_csv(
            job["path"], job["group"], job["end"], int(job["repeat_len"]), int(job["nj_size"]), job["coord_tag"]
        )
        for row in parsed:
            row["source_bytes"] = int(job["source_bytes"])
            key = (
                row["nj_size"], row["coord_tag"], row["group"], row["end"],
                row["sample"], row["offset"], row["overlap"], row["beyond"],
            )
            rows[key] = row
        summaries.append((job["group"], job["end"], job["path"].name, stats))
    return list(rows.values()), zeros, summaries


def main(argv: list[str] | None = None) -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--map", type=Path, help="CSV map; keep it out of git")
    parser.add_argument("--csv", type=Path, action="append", default=[], help="one CSV; requires one group, repeat length, and source size")
    parser.add_argument("--group", action="append", default=[], help="group code for each --csv, in the same order")
    parser.add_argument("--end", default="right", help="end stored on rows from --csv (default right)")
    parser.add_argument("--repeat-len", type=int, help="repeat length stored on rows from --csv; required with --csv")
    parser.add_argument("--nj-size", help="catalog size for every --csv; required with --csv")
    parser.add_argument("--coord-tag", help="catalog tag for every --csv; required with --csv")
    parser.add_argument("--source-bytes", action="append", default=[], help="transferred size of each --csv, in the same order")
    parser.add_argument("--out", type=Path, required=True, help="SQL file to write (under _incoming/, or outside the repo)")
    args = parser.parse_args(argv)
    if args.end not in ("right", "left"):
        raise SystemExit("--end must be right or left")
    jobs: list[dict] = []
    if args.map:
        jobs.extend(read_map(args.map))
    if args.csv:
        if args.repeat_len is None or args.repeat_len < 1:
            raise SystemExit("--repeat-len is required with --csv and must be a positive whole number")
        if args.nj_size is None or not str(args.nj_size).isdigit():
            raise SystemExit("--nj-size is required with --csv")
        if args.coord_tag is None:
            raise SystemExit("--coord-tag is required with --csv")
        if len(args.group) != len(args.csv) or len(args.source_bytes) != len(args.csv):
            raise SystemExit("--group and --source-bytes must be given once per --csv")
        for i, path in enumerate(args.csv):
            if not str(args.source_bytes[i]).isdigit():
                raise SystemExit("--source-bytes must be a whole number")
            jobs.append({
                "path": path,
                "group": exact_label(args.group[i], "--group"),
                "end": args.end,
                "repeat_len": int(args.repeat_len),
                "nj_size": int(args.nj_size),
                "coord_tag": exact_label(str(args.coord_tag), "--coord-tag", allow_empty=True),
                "source_bytes": int(args.source_bytes[i]),
            })
    if not jobs:
        raise SystemExit("pass --map or --csv; existing data was not changed")

    refuse_public_path(args.out)
    rows, zeros, summaries = collect(jobs)
    text = build_sql(rows, zeros)
    write_sql(args.out, text)
    print(f"wrote {args.out.name}: {len(rows)} rows, {len(zeros)} zero files")
    for group, end, name, stats in summaries:
        print(
            f"  {group} {end} from {name}: read {stats['read']}, unique {stats['unique']}, "
            f"duplicate rows {stats['duplicate']}, beyond {stats['beyond']}, "
            f"sequence conflicts {stats['seq_conflict']}"
        )


if __name__ == "__main__":
    try:
        main()
    except BrokenPipeError:
        sys.exit(0)
