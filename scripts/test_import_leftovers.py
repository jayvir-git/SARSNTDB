"""Run the leftover importer on synthetic files. No lab CSVs and no database."""
from __future__ import annotations

import re
import subprocess
import sys
import tempfile
from pathlib import Path

SCRIPT = Path(__file__).resolve().parent / "import_leftovers.py"
REPO = SCRIPT.parents[1]
FAILED = 0


def expect(cond: bool, msg: str) -> None:
    global FAILED
    if not cond:
        print("FAIL", msg)
        FAILED += 1
        return
    print("ok  ", msg)


def run(args: list[str]) -> subprocess.CompletedProcess[str]:
    return subprocess.run(
        [sys.executable, str(SCRIPT), *args],
        capture_output=True,
        text=True,
    )


def inserts(sql: str) -> int:
    return sum(1 for line in sql.splitlines() if line.startswith("INSERT INTO `leftover_detail_load`"))


def real_deletes(sql: str) -> list[str]:
    return [line for line in sql.splitlines() if line.startswith("DELETE FROM `leftover_detail` ")]


def flagged(path: Path, group: str, out: Path, end: str = "right", repeat: str = "4", size: str = "100", tag: str = "aa") -> list[str]:
    nbytes = str(path.stat().st_size) if path.is_file() else "0"
    return [
        "--csv", str(path),
        "--group", group,
        "--end", end,
        "--repeat-len", repeat,
        "--nj-size", size,
        "--coord-tag", tag,
        "--source-bytes", nbytes,
        "--out", str(out),
    ]


def main() -> None:
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        csv_path = root / "batch.csv"
        csv_path.write_text(
            "S1,AAAA,10,2\nS1,AAAA,10,2\nS1,CCCC,10,3\nS2,AAAA,10,2,1\n",
            encoding="utf-8",
        )
        out = root / "rows.sql"
        first = run(flagged(csv_path, "G", out))
        expect(first.returncode == 0, "importer accepts a synthetic file")
        sql = out.read_text(encoding="utf-8") if first.returncode == 0 else ""
        expect(inserts(sql) == 3, "a repeated triple is one row and two overlaps stay two rows")
        expect("AAAA" in sql and "CCCC" in sql, "both kept sequences are stored")
        expect(
            "INSERT INTO `leftover_read`" not in sql and "UPDATE `leftover_read`" not in sql and "DELETE FROM `leftover_read`" not in sql,
            "the legacy table is not changed",
        )
        expect("CREATE TABLE" not in sql, "generated SQL does not create junction tables")
        expect("GET_LOCK(" in sql, "each scope is locked for the whole replacement")
        expect("@load_token" in sql and "load_token='" not in sql, "the staging token is chosen when the SQL runs")
        expect(
            "START TRANSACTION;" in sql and sql.index("START TRANSACTION;") < sql.index("INSERT INTO `leftover_detail_load`"),
            "staging starts inside the transaction",
        )
        expect(
            "START TRANSACTION;" in sql and sql.index("START TRANSACTION;") < sql.index("DELETE FROM `leftover_detail` "),
            "the stored-row delete sits inside the transaction",
        )
        expect("DELETE FROM `leftover_detail_load`" in sql, "rows are staged before any stored row is deleted")
        expect("@loaded = @expect" in sql and "@bad = 0" in sql and "@leftover_ok" in sql, "a short or foreign stage does not delete stored rows")
        expect("INSERT INTO `leftover_file`" in sql, "the registry changes in the same script")
        expect(sql.index("DELETE FROM `leftover_detail_load`") < sql.index("COMMIT;"), "staging is cleared inside the transaction")
        expect(len(real_deletes(sql)) == 1 and "G" in real_deletes(sql)[0] and "100" in real_deletes(sql)[0] and "aa" in real_deletes(sql)[0], "only the loaded junction scope is deleted")
        second = run(flagged(csv_path, "G", out))
        expect(second.returncode == 0 and out.read_text(encoding="utf-8") == sql, "a second import writes the same SQL")

        conflict = root / "conflict.csv"
        conflict.write_text("S1,AAAA,10,2\nS1,TTTT,10,2\n", encoding="utf-8")
        conflict_out = root / "conflict.sql"
        conflict_run = run(flagged(conflict, "G", conflict_out))
        conflict_sql = conflict_out.read_text(encoding="utf-8") if conflict_run.returncode == 0 else ""
        expect(conflict_run.returncode == 0 and inserts(conflict_sql) == 1, "same triple with two sequences keeps one row")
        expect("sequence conflicts 1" in conflict_run.stdout, "a sequence conflict is counted")
        expect("AAAA" in conflict_sql and "TTTT" not in conflict_sql, "the first sequence is the one kept")

        kept = root / "kept.sql"
        kept.write_text("KEEP\n", encoding="utf-8")
        bad = root / "bad.csv"
        bad.write_text("S1,AAAA,nope,2\n", encoding="utf-8")
        bad_run = run(flagged(bad, "G", kept))
        expect(bad_run.returncode != 0 and kept.read_text(encoding="utf-8") == "KEEP\n", "malformed input leaves the previous file")

        empty = root / "empty.csv"
        empty.write_text("\n\n", encoding="utf-8")
        empty_run = run(flagged(empty, "G", kept))
        expect(empty_run.returncode != 0 and "verified zero" in (empty_run.stderr + empty_run.stdout) and kept.read_text(encoding="utf-8") == "KEEP\n", "whitespace is not a verified zero")

        short = root / "short.csv"
        short.write_text("S1,AAAA,10\n", encoding="utf-8")
        short_run = run(flagged(short, "G", kept))
        expect(short_run.returncode != 0 and kept.read_text(encoding="utf-8") == "KEEP\n", "a short row does not replace SQL")

        missing = run(flagged(root / "missing.csv", "G", kept))
        expect(missing.returncode != 0 and kept.read_text(encoding="utf-8") == "KEEP\n", "a missing file does not replace SQL")

        mismatch_args = flagged(csv_path, "G", kept)
        mismatch_args[mismatch_args.index("--source-bytes") + 1] = "0"
        mismatch = run(mismatch_args)
        expect(mismatch.returncode != 0 and kept.read_text(encoding="utf-8") == "KEEP\n", "a size mismatch is not a verified zero")

        zero = root / "zero.csv"
        zero.write_bytes(b"")
        zero_out = root / "zero.sql"
        zero_run = run(flagged(zero, "Z", zero_out))
        zero_sql = zero_out.read_text(encoding="utf-8") if zero_run.returncode == 0 else ""
        expect(zero_run.returncode == 0 and "confirmed_zero" in zero_sql and inserts(zero_sql) == 0, "a verified zero-byte file registers a zero and loads no detail rows")
        expect(
            "DELETE FROM `leftover_detail` " not in zero_sql
            and re.search(r"\b(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE)\b[^;]*\bleftover_read\b", zero_sql, re.I) is None,
            "a zero registration does not delete stored rows",
        )
        expect("populated_to_zero" in zero_sql, "a later populated-to-zero import can be flagged without a delete")
        zero_again = run(flagged(zero, "Z", zero_out))
        expect(zero_again.returncode == 0 and zero_out.read_text(encoding="utf-8") == zero_sql, "reimporting a verified zero writes the same SQL")

        no_len = run(["--csv", str(csv_path), "--group", "G", "--end", "right", "--nj-size", "100", "--coord-tag", "aa", "--source-bytes", str(csv_path.stat().st_size), "--out", str(kept)])
        expect(no_len.returncode != 0 and kept.read_text(encoding="utf-8") == "KEEP\n", "repeat length is required")

        no_tag = run(["--csv", str(csv_path), "--group", "G", "--end", "right", "--repeat-len", "4", "--nj-size", "100", "--source-bytes", str(csv_path.stat().st_size), "--out", str(kept)])
        expect(no_tag.returncode != 0 and kept.read_text(encoding="utf-8") == "KEEP\n", "a size without a tag does not write SQL")

        public = REPO / "sql" / "leftover_privacy_probe.sql"
        if public.exists():
            public.unlink()
        refused = run(flagged(csv_path, "G", public))
        expect(refused.returncode != 0 and not public.exists(), "SQL inside the repo and outside _incoming is refused")
        if public.exists():
            public.unlink()

        other = root / "other.csv"
        other.write_text("S9,GGGG,4,1\n", encoding="utf-8")
        same = root / "same.csv"
        same.write_text("S1,AAAA,10,2\n", encoding="utf-8")
        map_path = root / "map.csv"
        map_path.write_text(
            "csv,group,end,repeat_len,nj_size,coord_tag,source_bytes\n"
            + f"batch.csv,G,right,4,100,aa,{csv_path.stat().st_size}\n"
            + f"other.csv,H,left,4,100,bb,{other.stat().st_size}\n"
            + f"same.csv,G,right,4,100,bb,{same.stat().st_size}\n",
            encoding="utf-8",
        )
        mapped = root / "mapped.sql"
        map_run = run(["--map", str(map_path), "--out", str(mapped)])
        mapped_sql = mapped.read_text(encoding="utf-8") if map_run.returncode == 0 else ""
        expect(map_run.returncode == 0 and inserts(mapped_sql) == 5, "a map file loads each group and keeps one sample in two junctions")
        deletes = real_deletes(mapped_sql)
        expect(len(deletes) == 3 and any("aa" in line for line in deletes) and sum("bb" in line for line in deletes) == 2, "each junction scope is deleted separately")
        old_map = root / "old-map.csv"
        old_map.write_text("csv,group,end,repeat_len\nbatch.csv,G,right,4\n", encoding="utf-8")
        old_run = run(["--map", str(old_map), "--out", str(kept)])
        expect(old_run.returncode != 0 and kept.read_text(encoding="utf-8") == "KEEP\n", "a map without the catalog key is refused")
        blank_map = root / "blank-map.csv"
        blank_map.write_text("csv,group,end,repeat_len,nj_size,coord_tag,source_bytes\n", encoding="utf-8")
        blank_run = run(["--map", str(blank_map), "--out", str(kept)])
        expect(blank_run.returncode != 0 and kept.read_text(encoding="utf-8") == "KEEP\n", "an empty map does not replace SQL")

        dup_map = root / "dup-map.csv"
        dup_map.write_text(
            "csv,group,end,repeat_len,nj_size,coord_tag,source_bytes\n"
            + f"batch.csv,G,right,4,100,aa,{csv_path.stat().st_size}\n"
            + f"same.csv,G,right,4,100,aa,{same.stat().st_size}\n",
            encoding="utf-8",
        )
        dup_run = run(["--map", str(dup_map), "--out", str(kept)])
        expect(dup_run.returncode != 0 and kept.read_text(encoding="utf-8") == "KEEP\n", "two inputs for one scope are rejected")

        empty_tag_out = root / "empty-tag.sql"
        empty_tag = run(flagged(csv_path, "G", empty_tag_out, tag=""))
        empty_sql = empty_tag_out.read_text(encoding="utf-8") if empty_tag.returncode == 0 else ""
        expect(empty_tag.returncode == 0 and "''" in empty_sql, "an explicit empty tag is written into the SQL")

        extra = root / "extra.csv"
        extra.write_text("S2,TEST,1,3,0,extra\n", encoding="utf-8")
        extra_run = run(flagged(extra, "G", kept))
        expect(extra_run.returncode != 0 and kept.read_text(encoding="utf-8") == "KEEP\n", "an unexpected sixth field does not replace SQL")

        quoted = root / "quoted.csv"
        quoted.write_bytes(b'S2,TEST,1,"3\n')
        quoted_run = run(flagged(quoted, "G", kept))
        expect(quoted_run.returncode != 0 and kept.read_text(encoding="utf-8") == "KEEP\n", "an unterminated quoted number does not replace SQL")

        spaced = flagged(csv_path, "G ", kept)
        spaced_run = run(spaced)
        expect(spaced_run.returncode != 0 and kept.read_text(encoding="utf-8") == "KEEP\n", "a trailing space in the group does not replace SQL")
        spaced_tag = flagged(csv_path, "G", kept, tag="aa ")
        spaced_tag_run = run(spaced_tag)
        expect(spaced_tag_run.returncode != 0 and kept.read_text(encoding="utf-8") == "KEEP\n", "a trailing space in the tag does not replace SQL")
        expect("COLLATE utf8mb4_bin" in sql and "sarsnt_leftover_maint_" in sql and "COMMIT;" in sql, "identity checks and the maintenance lock are in the load")
        file_delete = sql.find("DELETE FROM `leftover_file`")
        file_insert = sql.find("INSERT INTO `leftover_file`")
        expect(
            "BEGIN NOT ATOMIC" in sql
            and "CREATE PROCEDURE" not in sql
            and "DROP PROCEDURE" not in sql
            and "CALL leftover_import_run" not in sql
            and "sarsnt_leftover_before_commit" not in sql
            and file_delete != -1
            and file_insert != -1
            and file_delete < file_insert,
            "the load is one anonymous block and removes the registry row before writing it",
        )

    if FAILED:
        print(FAILED, "failed")
        sys.exit(1)
    print("all ok")


if __name__ == "__main__":
    main()
