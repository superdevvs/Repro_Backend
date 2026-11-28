"""Run the pinned Laravel finance comparison inside the administrator-created sandbox."""
from __future__ import annotations

import argparse
from datetime import datetime
from hashlib import file_digest
import json
import os
from pathlib import Path, PurePosixPath
import re
import secrets
import shutil
import socket
import subprocess
import tarfile
import time

WHEEL_SHA = "e6b1d89711dd51f8f74b1631fe08f039e7d76cf67a42a323d3178f0f25762ed9"
NATIVE = Path("/opt/repro-mysql84-native/mysql-8.4.13")
MYSQLD_SHA = "e4f9d6b22966fb7b25e97faf830ee4c85d36153147401701b5ca67ccb92df681"
DATABASE = "repro_finance_data"
TOOLS = ("/usr/bin/nice", "-n", "10", "/usr/bin/ionice", "-c", "3")
STAGE = "preflight"


class Refused(RuntimeError):
    pass


def need(condition, reason):
    if not condition:
        raise Refused(reason)


def sha(path):
    with path.open("rb") as stream:
        return file_digest(stream, "sha256").hexdigest()


def load(path):
    return json.loads(path.read_bytes())


def stage(name):
    global STAGE
    STAGE = name
    print(json.dumps({"stage": name}), flush=True)


def run(args, environment, *, timeout=60, input=None, cwd=None):
    return subprocess.run(
        list(map(str, args)), env=environment, cwd=cwd, timeout=timeout,
        text=True, capture_output=True, input=input,
    )


def extract(archive, target, *, vendor_only=False):
    if vendor_only:
        need(not os.path.lexists(target / "vendor"), "dependency destination must be new")
    with tarfile.open(archive, "r:gz") as package:
        expected_bytes = 0
        names = set()
        for member in package:
            path = PurePosixPath(member.name)
            need(path.parts and not path.is_absolute() and ".." not in path.parts and "\\" not in member.name
                 and ":" not in path.parts[0] and path not in names, "invalid package member")
            need(member.isfile() or member.isdir(), "unsupported package member type")
            if vendor_only:
                need(path.parts[0] == "vendor" and (len(path.parts) > 1 or member.isdir()),
                     "dependency archive must contain only vendor files")
            names.add(path)
            expected_bytes += member.size
            need(len(names) <= 100_000 and expected_bytes <= 275_000_000, "package too large")
        for member in package.getmembers():
            path = target.joinpath(*PurePosixPath(member.name).parts)
            if member.isdir():
                path.mkdir(mode=0o700, parents=True, exist_ok=True)
                continue
            path.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
            with package.extractfile(member) as source, path.open("xb") as output:
                shutil.copyfileobj(source, output)
            path.chmod(0o700 if member.mode & 0o111 else 0o600)


def verify_vendor(project, git_lock):
    locked = json.loads(git_lock)["packages"]
    installed = load(project/"vendor/composer/installed.json")["packages"]
    def identities(rows):
        return {pkg["name"]: (pkg["version"], pkg.get("source", {}).get("reference"),
                             pkg.get("dist", {}).get("reference")) for pkg in rows}
    needs = identities(locked)
    need(needs and len(needs) == len(locked) and len(installed) == len(needs)
         and identities(installed) == needs, "installed production dependencies differ from candidate lock")


def prepare_app(options, work):
    tools = options.tools
    vendor = options.vendor_archive
    stage("preparing isolated application and locked dependencies")
    manifest = load(tools/"app-source.json")
    archive = tools/"app-source.tar.gz"
    need(manifest["release"] == options.release and sha(archive) == manifest["sha256"], "reviewed application source differs")
    need(sha(vendor) == options.vendor_sha256 and sha(tools/"pymysql.whl") == WHEEL_SHA, "reviewed dependency artifact differs")
    with tarfile.open(archive, "r:gz") as source:
        need(source.pax_headers.get("comment") == options.release, "source archive belongs to another commit")
        member = source.getmember("composer.lock")
        need(member.isfile() and 0 < member.size <= 8 * 1024 ** 2, "invalid candidate dependency lock")
        git_lock = source.extractfile(member).read()
    project = work/"app"
    project.mkdir(mode=0o700)
    extract(archive, project)
    extract(vendor, project, vendor_only=True)
    need((project / "composer.lock").read_bytes() == git_lock, "candidate dependency lock changed")
    verify_vendor(project, git_lock)
    need(not (project/".env").exists() and not (project/"bootstrap/cache/config.php").exists(),
         "unexpected application secrets/config cache")
    for path in ("bootstrap/cache", "storage/framework/cache/data", "storage/framework/sessions",
                 "storage/framework/views", "storage/logs", "storage/app/private"):
        (project/path).mkdir(mode=0o700, parents=True, exist_ok=True)
    return project


def probe(options, project, work, env, digest_key, phase, engine, configuration):
    stage(f"comparing {phase} on {engine}")
    file = work/f"{phase}-{engine}.json"
    with file.open("x") as output:
        json.dump({
            "phase":phase, "engine":engine, "project_root":str(project), "sandbox_root":str(work),
            "baseline_net":os.environ["REPRO_FINANCE_BASELINE_NET"], "as_of_utc":options.as_of_utc,
            "digest_key_file":str(digest_key), "database":configuration,
        }, output)
    result = run([*TOOLS, "/usr/bin/php8.3", "-d", "display_errors=0", "-d", "log_errors=0",
                  options.tools/"finance-probe.php", file], env,
                 cwd=project, timeout=540)
    lines = result.stdout.splitlines()
    need(len(lines) == 1 and len(lines[0]) < 98_304, "no bounded application digest")
    parsed = json.loads(lines[0])
    # The probe returns aggregate counts and HMACs only. The supervisor permits
    # a much smaller explicit success summary to leave the host.
    if result.returncode:
        labels = [parsed.get("step", ""), parsed.get("exception_type", ""), parsed.get("sqlstate", "")]
        detail = " ".join(label for label in labels if isinstance(label, str) and
                          re.fullmatch(r"[A-Za-z0-9_\\]{1,80}", label))
        raise Refused("isolated application probe refused"+(" "+detail if detail else ""))
    need(parsed.get("result") == "completed" and parsed.get("phase") == phase
         and parsed.get("as_of_utc") == options.as_of_utc and isinstance(parsed.get("values"), dict),
         "isolated application digest does not match the requested phase")
    return parsed


def comparisons(left, right):
    first, second = left["values"], right["values"]
    need(first.keys() == second.keys(), "probe result sections differ")
    return {key: first[key] == second[key] for key in sorted(first)}


def sql(argv, env, literal):
    return run(argv, env, input=literal, timeout=20)


def compare_target(options, work, project, private, sock, uuid, argv, password_environment, application_environment,
                   key, read_sqlite, write_sqlite):
    """Prepare restricted accounts on the new, socket-only instance; import and compare both application phases."""
    scope = chr(96) + DATABASE.replace("_", "\\_") + chr(96) + ".*"
    statements = f"CREATE DATABASE {DATABASE} CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin;"
    statements += (
        "CREATE DATABASE repro_mysql_control CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin;"
        "CREATE TABLE repro_mysql_control.writer_token (id TINYINT UNSIGNED NOT NULL PRIMARY KEY CHECK (id=1),"
        "application_database VARBINARY(64) NOT NULL, contract_version INT UNSIGNED NOT NULL) ENGINE=InnoDB;"
        f"INSERT INTO repro_mysql_control.writer_token VALUES (1,'{DATABASE}',1);"
    )
    accounts = {
        "repro_finance_load":"ALL",
        "repro_finance_report":"SELECT",
        "repro_finance_write":"SELECT, INSERT, UPDATE, DELETE",
    }
    secrets_for = {user:secrets.token_hex(24) for user in [*accounts, "root"]}
    for user, grants in accounts.items():
        statements += f"CREATE USER '{user}'@'localhost' IDENTIFIED BY '{secrets_for[user]}';"
        statements += f"GRANT {grants} ON {scope} TO '{user}'@'localhost';"
    statements += "GRANT SELECT, UPDATE (id) ON repro_mysql_control.writer_token TO 'repro_finance_write'@'localhost';"
    statements += f"ALTER USER CURRENT_USER() IDENTIFIED BY '{secrets_for['root']}';"
    need(sql(argv, password_environment, statements).returncode == 0, "invalid disposable MySQL grants")
    root_config = private/"root.cnf"
    root_config.write_text("[client]\npassword="+secrets_for["root"]+"\n")
    argv[1] = f"--defaults-file={root_config}"
    loader = private/"loader.json"
    loader.write_text(json.dumps({"unix_socket":str(sock), "user":"repro_finance_load",
                                  "password":secrets_for["repro_finance_load"]}))
    stage("importing and verifying the private MySQL clone")
    before = time.monotonic()
    imported = run([*TOOLS, "/usr/bin/python3", "-B", project/"scripts/mysql/migrate.py", "import-empty",
                    "--snapshot", options.snapshot, "--snapshot-sha256", options.snapshot_sha256,
                    "--output", private/"import", "--schema-sha256", options.schema_sha256, "--database", DATABASE,
                    "--expected-server-uuid", uuid, "--approved-exceptions", work/"approved-exceptions.json",
                    "--exceptions-file-sha256", options.exceptions_sha256, "--credentials", loader],
                   password_environment, timeout=1200, cwd=work)
    if imported.returncode:
        failure_path = private/"import/failure-private.json"
        if failure_path.is_file():
            failure = load(failure_path)
            reason = failure.get("type", "")
            if isinstance(reason, str) and re.fullmatch(r"[A-Za-z0-9_]{1,60}", reason):
                raise Refused("clone import stopped "+reason)
        raise Refused("clone import stopped")
    receipt = load(private/"import/result.json")
    import_ms = round((time.monotonic()-before)*1000)
    need(receipt["import_verified"] and receipt["mysql_warning_count"] == 0 and type(receipt["tables"]) is int and receipt["tables"] > 0
         and type(receipt["original_rows"]) is int and receipt["original_rows"] > 0
         and receipt["source_sha256"] == options.snapshot_sha256 and receipt["schema_sha256"] == options.schema_sha256
         and receipt["target_server_uuid"] == uuid and receipt["target_database"] == DATABASE,
         "clone import receipt differs")
    def configuration(user):
        return {"socket":str(sock), "name":DATABASE, "username":user,
                "password":secrets_for[user], "server_uuid":uuid}
    ready = sql(argv, password_environment, "SET GLOBAL super_read_only=ON; SELECT @@read_only,@@super_read_only;")
    need(ready.returncode == 0 and ready.stdout.strip() == "1\t1", "could not seal disposable MySQL reports")
    read_mysql = probe(options, project, work, application_environment, key, "reports", "mysql",
                       configuration("repro_finance_report"))
    reports = comparisons(read_sqlite, read_mysql)
    need(len(read_sqlite["values"]["weeks"]) == len(read_mysql["values"]["weeks"]) == 8,
         "eight report weeks not covered")
    writable = sql(argv, password_environment, "SET GLOBAL super_read_only=OFF; SET GLOBAL read_only=OFF; SELECT @@read_only,@@super_read_only;")
    need(writable.returncode == 0 and writable.stdout.strip() == "0\t0", "could not prepare private writes")
    write_mysql = probe(options, project, work, application_environment, key, "writes", "mysql",
                        configuration("repro_finance_write"))
    writes = comparisons(write_sqlite, write_mysql)
    return {"result":"finance-comparison-completed", "release":options.release, "snapshot_sha256":options.snapshot_sha256,
            "as_of_utc":options.as_of_utc, "report_results_equal":all(reports.values()),
            "generated_results_equal":all(writes.values()), "report_weeks_compared":8,
            "client_invoice_sample_count":write_sqlite["values"]["client_invoices"]["count"],
            "report_comparisons":reports, "generation_comparisons":writes,
            "mysql_import_ms":import_ms, "mysql_rows":receipt["original_rows"], "mysql_tables":receipt["tables"],
            "external_effects":0}


def execute(options, work):
    project = prepare_app(options, work)
    password_environment = {
        "PATH":"/usr/bin:/bin", "HOME":str(work), "TMPDIR":str(work), "LANG":"C.UTF-8",
        "PYTHONPATH":str(options.tools/"pymysql.whl"),
    }
    derivative = work/"sqlite-finance.sqlite"
    shutil.copyfile(options.snapshot, derivative)
    derivative.chmod(0o600)
    key = work/"comparison.key"
    key.write_bytes(secrets.token_bytes(32))
    key.chmod(0o600)
    need(sha(derivative) == options.snapshot_sha256, "test derivative differs from authorized snapshot")
    exceptions = work/"approved-exceptions.json"
    shutil.copyfile(options.approved_exceptions, exceptions)
    exceptions.chmod(0o600)
    need(sha(NATIVE/"bin/mysqld") == MYSQLD_SHA and sha(exceptions) == options.exceptions_sha256,
         "reviewed native binary/exception list differs")
    namespace = os.readlink("/proc/self/ns/net")
    need(os.geteuid() != 0 and namespace != os.environ["REPRO_FINANCE_BASELINE_NET"], "unisolated finance worker")
    for family in (socket.AF_INET, socket.AF_INET6):
        try:
            with socket.socket(family): pass
        except OSError:
            continue
        raise Refused("inet socket allowed within sandbox")
    application_environment = {k:v for k,v in password_environment.items() if k != "PYTHONPATH"}
    read_sqlite = probe(options, project, work, application_environment, key, "reports", "sqlite",
                        {"path":str(derivative)})
    write_sqlite = probe(options, project, work, application_environment, key, "writes", "sqlite",
                         {"path":str(derivative)})
    private = work/"native"
    private.mkdir(mode=0o700)
    data = private/"data"
    data.mkdir(mode=0o700)
    sock = private/"mysql.sock"
    base = [
        NATIVE/"bin/mysqld", "--no-defaults", f"--basedir={NATIVE}",
        f"--plugin-dir={NATIVE}/lib/mysql/plugin", f"--lc-messages-dir={NATIVE}/share/mysql-8.4",
        f"--datadir={data}", f"--tmpdir={private}", f"--log-error={private/'mysql.log'}",
    ]
    stage("initializing isolated native MySQL")
    start = run([*TOOLS, *base, "--initialize-insecure"], password_environment, timeout=90, cwd=work)
    need(start.returncode == 0, "private MySQL initialization failed")
    flags = [
        f"--socket={sock}", f"--pid-file={private/'mysql.pid'}", "--skip-networking", "--mysqlx=OFF",
        "--skip-log-bin", "--local-infile=OFF", "--event-scheduler=OFF", "--persisted-globals-load=OFF",
        "--performance-schema=OFF", "--skip-name-resolve", "--max-connections=12",
        "--innodb-buffer-pool-size=2G", "--innodb-redo-log-capacity=512M", "--max-allowed-packet=268435456",
        "--innodb-flush-log-at-trx-commit=1", "--sync-binlog=1", "--secure-file-priv=NULL",
        "--default-time-zone=+00:00", "--require-secure-transport=ON",
    ]
    argv = [NATIVE/"bin/mysql", "--no-defaults", "--no-login-paths", "--protocol=SOCKET",
            f"--socket={sock}", "-uroot", "--batch", "--skip-column-names", "--connect-timeout=2"]
    server = subprocess.Popen(list(map(str, [*TOOLS, *base, *flags])), env=password_environment, cwd=work,
                              stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        for _ in range(160):
            need(server.poll() is None, "private MySQL stopped")
            alive = sql(argv, password_environment, "SELECT VERSION(),@@server_uuid,@@skip_networking,@@log_bin,@@event_scheduler;")
            if alive.returncode == 0:
                break
            time.sleep(.25)
        version, uuid, no_tcp, logs, events = alive.stdout.strip().split("\t")
        need(version == "8.4.13" and re.fullmatch(r"[a-f0-9-]{36}", uuid)
             and (no_tcp, logs, events) == ("1", "0", "OFF"), "private MySQL settings differ")
        return compare_target(options, work, project, private, sock, uuid, argv, password_environment,
                              application_environment, key, read_sqlite, write_sqlite)
    finally:
        if server.poll() is None:
            server.terminate()
            try:
                server.wait(timeout=25)
            except subprocess.TimeoutExpired:
                server.kill()
                server.wait(timeout=5)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for key in ("snapshot", "vendor-archive", "approved-exceptions", "work", "tools"):
        parser.add_argument("--"+key, type=Path, required=True)
    for key in ("snapshot-sha256", "release", "as-of-utc", "schema-sha256", "vendor-sha256", "exceptions-sha256"):
        parser.add_argument("--" + key, required=True)
    options = parser.parse_args()
    need(re.fullmatch(r"[0-9a-f]{40}", options.release)
         and all(re.fullmatch(r"[0-9a-f]{64}", value) for value in (options.snapshot_sha256, options.schema_sha256,
                                                                     options.vendor_sha256, options.exceptions_sha256))
         and datetime.strptime(options.as_of_utc, "%Y-%m-%dT%H:%M:%SZ").strftime("%Y-%m-%dT%H:%M:%SZ") == options.as_of_utc
         and options.snapshot.is_file(), "invalid release, capture or artifact identity")
    need(options.work == options.work.resolve(strict=True) and options.work.stat().st_uid == os.geteuid(),
         "invalid private writable workspace")
    os.umask(0o077)
    return execute(options, options.work)


if __name__ == "__main__":
    try:
        print(json.dumps(main(), sort_keys=True), flush=True)
    except Exception as error:
        print(json.dumps({"result":"finance-comparison-refused", "stage":STAGE,
                          "reason":str(error) if isinstance(error, Refused) else type(error).__name__}), flush=True)
        raise SystemExit(1)
