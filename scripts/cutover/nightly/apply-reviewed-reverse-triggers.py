"""Complete the reviewed triggers on the nightly runner's disposable MySQL target."""
import argparse
from contextlib import closing
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import re
import sqlite3
import sys
import uuid

sys.dont_write_bytecode = True
TARGET = "repro_nightly_data"
REPO = Path(__file__).resolve().parents[3]
CASCADE = "database/schema/mysql-cascade-triggers.json"
IGUIDE = "database/migrations/2026_11_22_120200_preserve_iguide_lab_project_deletion.php"
EXPORTER = "scripts/mysql/export-sqlite.py"
PINNED = {
    CASCADE: "08922e0552dd8f04f4f5d4e3a5fc48883785b4da4af312f305c4253471b2e625",
    IGUIDE: "fc8336e63e6cee1baf0ddcc1a4d86d2c043f559c49b6fc31850bc0fabfbf13dc",
    EXPORTER: "b4db29d5289a3f2bde2cd8223b9134ee3c4a6d42146a1b27871bab6e46ba9874",
    "scripts/mysql/migrate.py": "a4028fb2207ee1612f0c8793a464322a0d9cdfbb0f0b671d75aa741f50ae1395",
    "scripts/mysql/conversion.py": "f2d503b8b11822e85f596b6de8457e24c862f136a821df740a8cb082eb413b31",
    "scripts/mysql/type-policy.json": "41e61ab85d9a603ff66d160c9a63e898028217dec487ca8284c9495ce2ff1706",
}


class Refused(Exception):
    pass


def require(condition, reason):
    if not condition:
        raise Refused(reason)


def digest(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def normalized(body):
    # MySQL preserves quoted values. Ignore formatting only outside SQL literals.
    quoted = r"""('(?:''|\\.|[^'\\])*'|`(?:``|[^`])*`|"(?:""|\\.|[^"\\])*")"""
    return tuple(part if index % 2 else " ".join(part.split()) for index, part in enumerate(re.split(quoted, body)))


def prepare(root, template, snapshot_hash):
    require(root.resolve(strict=True) == REPO, "candidate_checkout_differs")
    for path, expected_hash in PINNED.items():
        require(digest(root / path) == expected_hash, "reviewed_release_bytes_differ")
    path = root / EXPORTER
    sys.path.insert(0, str(path.parent))
    spec = importlib.util.spec_from_file_location("rehearsal_reverse", path)
    reverse = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(reverse)
    require(not template.is_symlink() and re.fullmatch(r"[a-f0-9]{64}", snapshot_hash), "invalid_snapshot_pin")
    source = template.resolve(strict=True)
    require(not any(os.path.lexists(str(source) + suffix) for suffix in ("-wal", "-shm", "-journal")), "snapshot_sidecar_present")
    require(digest(source) == snapshot_hash, "snapshot_hash_changed")
    with closing(sqlite3.connect(source.as_uri() + "?mode=ro&immutable=1", uri=True)) as db:
        shape = {name: {row[1] for row in db.execute("PRAGMA table_info(" + reverse.core.q(name) + ")")}
                 for name, in db.execute("SELECT name FROM sqlite_schema WHERE type='table' AND NOT name LIKE 'sqlite_%'")}
        base = reverse.migrate.sqlite_triggers(db)
    extra = {}
    manifest = json.loads((root / CASCADE).read_text())
    require(len(manifest) == 10, "unexpected_cascade_manifest_count")
    for definition in manifest:
        name, table, event, sql = (definition[key] for key in ("name", "table", "event", "sql"))
        header = f"CREATE TRIGGER \x60{name}\x60 BEFORE {event} ON \x60{table}\x60 FOR EACH ROW "
        require(name not in extra and table in shape and event in {"UPDATE", "DELETE"} and sql.startswith(header),
                "invalid_cascade_manifest_statement")
        extra[name] = ("BEFORE", event, table, sql[len(header):], sql)
    migration = (root / IGUIDE).read_text()
    cleanup = re.findall(r"'(DELETE FROM iguide_lab_[a-z_]+ WHERE project_id = OLD\.id;)'", migration)
    body = "BEGIN " + "\n".join(cleanup) + " END"
    require(len(cleanup) == 8 and len(set(cleanup)) == 8
            and hashlib.sha256(" ".join(body.split()).encode()).hexdigest() == reverse.IGUIDE_PROJECT_TRIGGER_SHA256,
            "iguide_trigger_body_differs")
    name = reverse.IGUIDE_PROJECT_TRIGGER
    header = f"CREATE TRIGGER {name} BEFORE DELETE ON iguide_lab_projects FOR EACH ROW "
    require("'" + header + "'.$body" in migration, "iguide_trigger_statement_differs")
    extra[name] = ("BEFORE", "DELETE", "iguide_lab_projects", body,
                   header + body)
    expected = reverse.expected_source_triggers(shape.keys(), base)
    require(not (base.keys() & extra.keys()) and expected == base.keys() | extra.keys(), "reverse_trigger_set_differs")
    return reverse, shape, reverse.migrate.translated_triggers(base), extra, expected


def worker_identity(options):
    worker = options.worker
    require(os.name == "posix" and os.geteuid() != 0, "nonroot_nightly_user_required")
    require(worker is not None and worker.is_absolute() and worker == worker.resolve(strict=True)
            and re.fullmatch(r"work-[a-f0-9]{12}", worker.name)
            and re.fullmatch(r"\d{4}-\d{2}-\d{2}", worker.parent.name), "invalid_worker_root")
    for path in (worker, worker.parent, worker / "data", worker / "import"):
        require(not path.is_symlink() and path.is_dir() and path.stat().st_uid == os.geteuid()
                and not path.stat().st_mode & 0o077, "worker_directory_not_private")
    require(options.credentials == worker / "transfer.json" and options.schema_template == worker.parent / "snapshot.sqlite"
            and isinstance(options.expected_server_uuid, str)
            and str(uuid.UUID(options.expected_server_uuid)) == options.expected_server_uuid,
            "invalid_connection_pin")
    return worker


def check_triggers(found, base, extra, expected, *, complete):
    names = found.keys()
    require(base.keys() <= names <= expected and (not complete or names == expected), "unknown_or_missing_trigger")
    for name, row in found.items():
        timing, event, table, body = base[name] if name in base else extra[name][:4]
        require(row["DEFINER"] == "repro_transfer@localhost", "stored_trigger_definer_differs")
        require((row["ACTION_TIMING"], row["EVENT_MANIPULATION"], row["EVENT_OBJECT_TABLE"],
                 normalized(row["ACTION_STATEMENT"])) == (timing, event, table, normalized(body)),
                "stored_trigger_definition_differs")


def apply(options, reverse, shape, base, extra, expected):
    worker = worker_identity(options)
    config = reverse.migrate.protected_json(options.credentials)
    socket = worker / "mysql.sock"
    data = worker / "data"
    require(set(config) == {"unix_socket", "user", "password"} and config["unix_socket"] == str(socket)
            and config["user"] == "repro_transfer"
            and not socket.is_symlink() and socket.is_socket() and socket.stat().st_uid == os.geteuid()
            and not data.is_symlink() and data.is_dir() and data.stat().st_uid == os.geteuid(),
            "socket_or_data_outside_private_worker")
    receipt = reverse.migrate.protected_json(worker / "import/result.json")
    require(receipt.get("mode") == "import-empty" and receipt.get("import_verified") is True and receipt.get("target_database") == TARGET
            and receipt.get("target_server_uuid") == options.expected_server_uuid
            and receipt.get("source_sha256") == options.snapshot_sha256
            and receipt.get("tables") == len(shape) and receipt.get("triggers") == len(base)
            and receipt.get("mysql_warning_count") == 0, "guarded_import_receipt_differs")
    core = reverse.core
    require(core.pymysql is not None, "pinned_pymysql_missing")
    with core.WarningCheckedConnection(**config, database=TARGET, charset="utf8mb4",
                                       autocommit=True, connect_timeout=5, read_timeout=30, write_timeout=30) as db:
        with db.cursor(core.pymysql.cursors.DictCursor) as cursor:
            cursor.execute("SELECT DATABASE() AS name, CURRENT_USER() AS account, VERSION() AS version, @@server_uuid AS uuid, @@socket AS socket, "
                           "@@datadir AS data, @@skip_networking AS local_only, @@log_bin AS binlog, "
                           "@@SESSION.foreign_key_checks AS fk, @@SESSION.sql_notes AS notes, "
                           "@@GLOBAL.read_only AS read_only, @@GLOBAL.super_read_only AS super_read_only")
            identity = cursor.fetchone()
            require(identity["name"] == TARGET and identity["account"] == "repro_transfer@localhost"
                    and identity["version"] == "8.4.13" and identity["uuid"] == options.expected_server_uuid
                    and Path(identity["socket"]) == socket and Path(identity["data"]) == data
                    and (identity["local_only"], identity["binlog"], identity["fk"], identity["notes"],
                         identity["read_only"], identity["super_read_only"]) == (1, 1, 1, 1, 0, 0),
                    "server_identity_or_settings_differ")
            # Reading the deprecated @@binlog_format directly emits a warning.
            cursor.execute("SHOW GLOBAL VARIABLES WHERE Variable_name IN "
                           "('binlog_format','binlog_row_image','gtid_mode','sync_binlog','innodb_flush_log_at_trx_commit')")
            settings = {row["Variable_name"]: row["Value"] for row in cursor.fetchall()}
            require(settings == {"binlog_format": "ROW", "binlog_row_image": "FULL", "gtid_mode": "ON",
                                 "sync_binlog": "1", "innodb_flush_log_at_trx_commit": "1"},
                    "durable_reverse_profile_differs")
            cursor.execute("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()")
            actual = {}
            for row in cursor.fetchall():
                actual.setdefault(row["TABLE_NAME"], set()).add(row["COLUMN_NAME"])
            require(actual == shape, "source_and_target_column_sets_differ")
            metadata_sql = ("SELECT TRIGGER_NAME,DEFINER,ACTION_TIMING,EVENT_MANIPULATION,EVENT_OBJECT_TABLE,ACTION_STATEMENT "
                            "FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()")
            cursor.execute(metadata_sql)
            found = {row["TRIGGER_NAME"]: row for row in cursor.fetchall()}
            check_triggers(found, base, extra, expected, complete=False)
            for name, (_, _, _, _, sql) in extra.items():
                if name not in found:
                    cursor.execute(sql)
            cursor.execute(metadata_sql)
            completed = cursor.fetchall()
            reverse.verify_source_triggers(shape.keys(), base, completed, expected)
            check_triggers({row["TRIGGER_NAME"]: row for row in completed}, base, extra, expected, complete=True)
    return len(extra.keys() - found.keys())


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--code-root", type=Path, required=True)
    parser.add_argument("--schema-template", type=Path, required=True)
    parser.add_argument("--snapshot-sha256", required=True)
    parser.add_argument("--worker", type=Path)
    parser.add_argument("--credentials", type=Path)
    parser.add_argument("--expected-server-uuid")
    parser.add_argument("--check-inputs-only", action="store_true")
    options = parser.parse_args()
    reverse, shape, base, extra, expected = prepare(options.code_root, options.schema_template, options.snapshot_sha256)
    installed = None if options.check_inputs_only else apply(options, reverse, shape, base, extra, expected)
    print(json.dumps({"result": "reviewed-trigger-inputs-verified" if installed is None else "reviewed-triggers-verified",
                      "table_count": len(shape), "base_triggers": len(base), "reviewed_extra_triggers": len(extra),
                      "expected_mysql_triggers": len(expected), "triggers_created": installed,
                      "target_database": TARGET, "server_uuid": options.expected_server_uuid,
                      "manifest_sha256": PINNED[CASCADE], "iguide_migration_sha256": PINNED[IGUIDE],
                      "snapshot_sha256": options.snapshot_sha256}, sort_keys=True), flush=True)


if __name__ == "__main__":
    try:
        main()
    except Exception as error:
        code = error.args[0] if error.args and isinstance(error.args[0], int) else None
        print(json.dumps({"result": "reviewed-trigger-setup-refused", "error_type": type(error).__name__,
                          "reason": str(error) if isinstance(error, Refused) else None, "numeric_code": code,
                          "mysql_conditions": getattr(error, "conditions", [])}), flush=True)
        sys.exit(1)
