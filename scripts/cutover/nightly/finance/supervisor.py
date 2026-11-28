"""Run one pinned finance rehearsal in a transient, networkless system service."""
from __future__ import annotations

import argparse
from contextlib import contextmanager
from datetime import datetime
import errno
import fcntl
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import pwd
import grp
import re
import shutil
import signal
import stat
import subprocess
import sys
import tarfile
import time


HOME = Path("/home/maverick")
STAGE_PARENT = Path("/var/lib/repro-nightly-finance")
STAGE_NAME = "active"
UNIT = "repro-nightly-finance-private.service"
INPUT = Path("/tmp/repro-private-finance-input")
WORK = Path("/tmp/repro-private-finance-work")
NATIVE_BIN = Path("/opt/repro-mysql84-native/mysql-8.4.13/bin/mysqld")
POLICY = Path("/etc/repro-nightly-finance/policy.json")
STATE_DIR = HOME / "repro-nightly"
AUDIT_UID = 1000
FIXTURE_UID = 65534
SYSTEMCTL = "/usr/bin/systemctl"
CLEANUP_TIMEOUT = 35
RUNTIME = 3000
GIB = 1024 ** 3
MAX_REPORT = 2 * 1024 * 1024
FIXTURE_ENV = {
    "PATH": "/usr/bin:/bin",
    "LANG": "C.UTF-8",
    "LC_ALL": "C.UTF-8",
    "SYSTEMD_COLORS": "0",
    "SYSTEMD_PAGER": "",
}

# Run before opening the supplied snapshot or starting PHP/MySQL. Calling
# run_path keeps the per-process identity and namespaces used in these probes.
ENTRY = """
import errno
import json
import os
from pathlib import Path
import re
import runpy
import socket
import sys
import time


def fail(reason):
    print("REPRO_FINANCE_CAGE=" + json.dumps({"passed": False, "reason": reason}), flush=True)
    raise SystemExit(97)


if os.getuid() != 65534 or os.getgid() != 65534 or set(os.getgroups()) - {65534}:
    fail("service-identity")
status = dict(line.split(":", 1) for line in Path("/proc/self/status").read_text().splitlines() if ":" in line)
if status.get("NoNewPrivs", "").strip() != "1" or any(
    int(status.get(key, "1").strip(), 16) for key in ("CapEff", "CapPrm", "CapBnd", "CapAmb")
):
    fail("privilege-bounds")
baseline = os.environ["REPRO_FINANCE_BASELINE_NET"]
network = os.readlink("/proc/self/ns/net")
if not re.fullmatch(r"net:\\[[0-9]+\\]", network) or network == baseline:
    fail("network-namespace-shared")
for family in (socket.AF_INET, socket.AF_INET6):
    try:
        candidate = socket.socket(family, socket.SOCK_STREAM)
    except OSError as error:
        if error.errno not in (errno.EAFNOSUPPORT, errno.EPERM, errno.EACCES):
            fail("unexpected-network-probe-error")
    else:
        candidate.close()
        fail("inet-family-available")
with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM):
    pass
for path in ("/home/maverick", "/var/www/backend", "/var/lib/repro-mysql84-native",
             "/etc/repro-mysql84-native", "/var/lib/mysql", "/run/mysqld", "/mnt/16tb", "/root"):
    try:
        descriptor = os.open(path, os.O_RDONLY | os.O_DIRECTORY | os.O_CLOEXEC)
    except (FileNotFoundError, PermissionError):
        continue
    os.close(descriptor)
    fail("production-directory-readable")
if any(os.path.exists(path) for path in ("/run/systemd/private", "/run/docker.sock")):
    fail("production-socket-visible")
input_path = Path("/tmp/repro-private-finance-input")
work_path = Path("/tmp/repro-private-finance-work")
if not os.statvfs(input_path).f_flag & os.ST_RDONLY:
    fail("input-mount-not-read-only")
if os.statvfs(work_path).f_flag & os.ST_RDONLY:
    fail("private-work-mount-not-writable")
if not os.statvfs("/opt/repro-mysql84-native").f_flag & os.ST_RDONLY:
    fail("vendor-native-mount-not-read-only")
print("REPRO_FINANCE_CAGE=" + json.dumps({
    "passed": True, "uid": os.getuid(), "inet_families_denied": True,
    "read_only_input": True, "private_network_namespace": True,
    "production_paths_hidden": True,
}), flush=True)
with (work_path / ".cage-ready").open("x", encoding="ascii") as ready:
    ready.write("preflight-passed\\n")
deadline = time.monotonic() + 900
while not (input_path / ".inputs-ready").is_file():
    if time.monotonic() >= deadline:
        fail("approved-inputs-not-delivered")
    time.sleep(0.25)
if not os.statvfs(input_path / "snapshot.sqlite").f_flag & os.ST_RDONLY:
    fail("snapshot-mount-not-read-only")
sys.argv = sys.argv[1:]
runpy.run_path(sys.argv[0], run_name="__main__")
"""


class Refused(RuntimeError):
    """An actionable refusal label that contains no customer content."""


def need(ok: bool, reason: str) -> None:
    if not ok:
        raise Refused(reason)


def command(*argv: str, timeout: int = 8) -> subprocess.CompletedProcess:
    return subprocess.run(argv, env=FIXTURE_ENV, capture_output=True, text=True, timeout=timeout, check=False)


def unit_state(unit: str) -> dict[str, str]:
    state = command(SYSTEMCTL, "show", "--no-pager", "--property=LoadState,ActiveState,InvocationID,ControlGroup,Job", unit)
    return dict(line.split("=", 1) for line in state.stdout.splitlines() if "=" in line)


def available_fixture_identity() -> bool:
    account, group = pwd.getpwnam("nobody"), grp.getgrnam("nogroup")
    if (account.pw_uid, account.pw_gid, group.gr_gid, account.pw_shell) != (
        FIXTURE_UID, FIXTURE_UID, FIXTURE_UID, "/usr/sbin/nologin"
    ):
        return False
    for proc in Path("/proc").iterdir():
        if proc.name.isdecimal():
            try:
                status = (proc / "status").read_text().splitlines()
                identity = next((line.split()[1:] for line in status if line.startswith("Uid:")), [])
                if str(FIXTURE_UID) in identity:
                    return False
            except FileNotFoundError:
                continue
    return True


@contextmanager
def private_file(path: Path, *, limit: int):
    need(path.is_absolute() and path.is_relative_to(HOME) and path.resolve(strict=True) == path,
         "reviewed-input-must-be-a-canonical-maverick-file")
    with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK | os.O_NOATIME), "rb") as source:
        info = os.fstat(source.fileno())
        need(stat.S_ISREG(info.st_mode) and info.st_uid == AUDIT_UID and info.st_nlink == 1
             and stat.S_IMODE(info.st_mode) == 0o600 and 0 < info.st_size <= limit,
             "reviewed-input-must-be-owner-only-and-bounded")
        yield source, info


def clone(input_path: Path, output_path: Path, expected: str, *, limit: int) -> str:
    method = "reflink"
    with private_file(input_path, limit=limit) as (source, first), output_path.open("x+b") as target:
        try:
            # Linux FICLONE from linux/fs.h. Only the new derivative is written.
            fcntl.ioctl(target.fileno(), 0x40049409, source.fileno())
        except OSError as error:
            if error.errno not in (errno.EOPNOTSUPP, errno.ENOTTY, errno.EXDEV, errno.EINVAL, errno.ENOSYS):
                raise
            method = "copy"
            shutil.copyfileobj(source, target, length=4 * 1024 * 1024)
        target.flush()
        target.seek(0)
        actual = hashlib.file_digest(target, "sha256").hexdigest()
        last = os.fstat(source.fileno())
        need((first.st_dev, first.st_ino, first.st_mtime_ns, first.st_ctime_ns, first.st_size) ==
             (last.st_dev, last.st_ino, last.st_mtime_ns, last.st_ctime_ns, last.st_size) and
             os.fstat(target.fileno()).st_size == first.st_size and actual == expected,
             "reviewed-input-content-differs")
        os.fchown(target.fileno(), 0, FIXTURE_UID)
        os.fchmod(target.fileno(), 0o440)
    return method


def extract_code(packet: Path, pin: str, directory: Path) -> None:
    reserved = {"snapshot.sqlite", "locked-vendor.tar.gz", "reviewed-exceptions.json", "entry.py", ".inputs-ready"}
    with private_file(packet, limit=384 * 1024 ** 2) as (source, _):
        need(hashlib.file_digest(source, "sha256").hexdigest() == pin, "worker-packet-digest-differs")
        source.seek(0)
        # Read the pin-verified compressed bytes again through the same descriptor.
        # The final rehash rejects changes before the worker is started.
        with tarfile.open(fileobj=source, mode="r:*") as bundle:
            seen: set[PurePosixPath] = set()
            total = 0
            for member in bundle:
                relative = PurePosixPath(member.name)
                need(not relative.is_absolute() and relative.parts and
                     all(part not in (".", "..") and re.fullmatch(r"[A-Za-z0-9_.-]+", part)
                         for part in relative.parts) and relative.parts[0] not in reserved and relative not in seen,
                     "unsafe-packet-path")
                need(member.isdir() or member.isreg(), "unsupported-packet-member")
                seen.add(relative)
                total += member.size
                need(len(seen) <= 50000 and 0 <= total <= GIB, "packet-extracted-size-exceeded")
                target = directory.joinpath(*relative.parts)
                if member.isdir():
                    target.mkdir(mode=0o700, parents=True, exist_ok=True)
                    continue
                target.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
                with bundle.extractfile(member) as contents, target.open("xb") as output:
                    shutil.copyfileobj(contents, output)
        source.seek(0)
        need(hashlib.file_digest(source, "sha256").hexdigest() == pin, "worker-packet-changed-during-extraction")
    need((directory / "worker.py").is_file(), "worker-entry-missing")
    (directory / "entry.py").write_text(ENTRY, encoding="utf-8")
    for root, dirs, files in os.walk(directory):
        for name in (*dirs, *files):
            path = Path(root) / name
            os.chown(path, 0, FIXTURE_UID)
            path.chmod(0o550 if name in dirs else 0o440)


def cleanup_unit(unit: str) -> bool:
    boundary = Path("/sys/fs/cgroup/system.slice") / unit
    try:
        state = unit_state(unit)
        if state.get("LoadState") != "not-found":
            command(SYSTEMCTL, "stop", "--no-pager", unit, timeout=CLEANUP_TIMEOUT)
            command(SYSTEMCTL, "reset-failed", unit)
        deadline = time.monotonic() + 7
        while time.monotonic() < deadline:
            current = unit_state(unit)
            if current.get("LoadState") == "not-found" and current.get("ActiveState") == "inactive" and not boundary.exists():
                return True
            time.sleep(0.25)
    except (OSError, subprocess.SubprocessError):
        pass
    return False


def execute_unit(unit: str, stage: Path, options: argparse.Namespace, report: dict) -> None:
    source, work = stage / "input", stage / "work"
    baseline = os.readlink("/proc/self/ns/net")
    need(re.fullmatch(r"net:\[[0-9]+\]", baseline), "host-network-namespace-unavailable")
    properties = (
        "User=nobody", "Group=nogroup", "Slice=system.slice", "PrivateNetwork=yes", "PrivateTmp=yes",
        "PrivateDevices=yes", "PrivateIPC=yes", "NoNewPrivileges=yes", "ProtectSystem=strict",
        "ProtectHome=yes", "ProtectKernelTunables=yes", "ProtectKernelModules=yes", "ProtectKernelLogs=yes",
        "ProtectControlGroups=yes", "ProtectProc=invisible",
        "RestrictAddressFamilies=AF_UNIX", "RestrictNamespaces=yes", "RestrictRealtime=yes",
        "RestrictSUIDSGID=yes", "CapabilityBoundingSet=", "AmbientCapabilities=",
        "TemporaryFileSystem=/var:ro /run:ro /opt:ro",
        f"BindReadOnlyPaths={source}:{INPUT} {NATIVE_BIN.parents[1]}:{NATIVE_BIN.parents[1]}",
        f"BindPaths={work}:{WORK}", f"ReadWritePaths={WORK}",
        "InaccessiblePaths=-/etc/mysql -/etc/repro-mysql84-native -/mnt -/media -/srv",
        "SystemCallFilter=~@mount @reboot @swap @raw-io @privileged", "UMask=0077",
        f"Environment=HOME={WORK} TMPDIR={WORK} REPRO_FINANCE_BASELINE_NET={baseline}",
        f"WorkingDirectory={WORK}", "Nice=10", "IOWeight=25", "CPUQuota=200%",
        "MemoryMax=6G", "TasksMax=128", "KillMode=control-group", "TimeoutStopSec=25s",
        f"RuntimeMaxSec={RUNTIME}s",
    )
    argv = [
        "/usr/bin/systemd-run", "--quiet", "--wait", "--pipe", "--collect", "--service-type=exec", "--unit", unit,
        *(f"--property={property}" for property in properties),
        "/usr/bin/python3", "-I", "-B", str(INPUT / "entry.py"), str(INPUT / "worker.py"),
        "--snapshot", str(INPUT / "snapshot.sqlite"), "--snapshot-sha256", options.snapshot_sha256,
        "--vendor-archive", str(INPUT / "locked-vendor.tar.gz"),
        "--approved-exceptions", str(INPUT / "reviewed-exceptions.json"),
        "--work", str(WORK), "--tools", str(INPUT), "--release", options.release,
        "--as-of-utc", options.as_of_utc, "--schema-sha256", options.schema_sha256,
        "--vendor-sha256", options.vendor_archive_sha256, "--exceptions-sha256", options.exceptions_sha256,
    ]
    worker_output = stage / "worker.stdout"
    with worker_output.open("xb") as stream:
        process = subprocess.Popen(argv, env=FIXTURE_ENV, stdin=subprocess.DEVNULL, stdout=stream,
                                   stderr=subprocess.DEVNULL)
        try:
            deadline = time.monotonic() + 45
            ready = work / ".cage-ready"
            cage_ready = False
            while process.poll() is None and time.monotonic() < deadline:
                if ready.is_file():
                    with os.fdopen(os.open(ready, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), "rb") as marker:
                        info = os.fstat(marker.fileno())
                        cage_ready = stat.S_ISREG(info.st_mode) and info.st_uid == FIXTURE_UID and (
                            marker.read(32) == b"preflight-passed\n"
                        )
                    if cage_ready:
                        break
                time.sleep(0.25)
            if cage_ready:
                print("REPRO_PRIVATE_FINANCE_STAGE=isolated preflight passed", flush=True)
                report["snapshot_derivative"] = clone(options.snapshot, source / "snapshot.sqlite",
                                                        options.snapshot_sha256, limit=16 * GIB)
                clone(options.vendor_archive, source / "locked-vendor.tar.gz", options.vendor_archive_sha256, limit=GIB)
                clone(options.approved_exceptions, source / "reviewed-exceptions.json", options.exceptions_sha256,
                      limit=4 * 1024 ** 2)
                # Publish only after all three exact inputs have been checked.
                with (source / ".inputs-ready").open("x", encoding="ascii") as ready_file:
                    os.fchown(ready_file.fileno(), 0, FIXTURE_UID)
                    os.fchmod(ready_file.fileno(), 0o440)
                print("REPRO_PRIVATE_FINANCE_STAGE=private inputs checked", flush=True)
                announced = set()
                limit = time.monotonic() + RUNTIME + 35
                while process.poll() is None and time.monotonic() < limit:
                    need(worker_output.stat().st_size <= MAX_REPORT, "worker-report-too-large")
                    for line in worker_output.read_text(encoding="utf-8").splitlines():
                        if not line.startswith("{"):
                            continue
                        try:
                            milestone = json.loads(line).get("stage", "")
                        except (ValueError, AttributeError):
                            continue
                        if isinstance(milestone, str) and re.fullmatch(
                            r"[a-z][a-z A-Z0-9-]{2,78}", milestone
                        ) and milestone not in announced:
                            print("REPRO_PRIVATE_FINANCE_STAGE=" + milestone, flush=True)
                            announced.add(milestone)
                    time.sleep(2)
                need(process.poll() is not None, "worker-rehearsal-timeout")
        finally:
            if process.poll() is None:
                process.terminate()
                try:
                    process.wait(timeout=10)
                except subprocess.TimeoutExpired:
                    process.kill()
                    process.wait(timeout=10)
    need(worker_output.stat().st_size <= MAX_REPORT, "worker-report-too-large")
    lines = worker_output.read_text(encoding="utf-8").splitlines()
    cages = [json.loads(line.removeprefix("REPRO_FINANCE_CAGE=")) for line in lines
             if line.startswith("REPRO_FINANCE_CAGE=")]
    if len(cages) == 1 and isinstance(cages[0], dict) and cages[0].get("passed") is False:
        reason = cages[0].get("reason")
        if isinstance(reason, str) and re.fullmatch(r"[a-z-]{1,80}", reason):
            report["cage_refusal"] = reason
    need(len(cages) == 1 and isinstance(cages[0], dict) and cages[0].get("passed") is True,
         "cage-could-not-prove-isolation")
    report["isolation"] = cages[0]
    need("snapshot_derivative" in report and (source / ".inputs-ready").is_file(), "cage-ready-handshake-not-observed")
    report["worker_exit"] = process.returncode
    need(lines and not lines[-1].startswith("REPRO_FINANCE_CAGE="), "worker-summary-missing")
    summary = json.loads(lines[-1])
    need(isinstance(summary, dict), "worker-summary-must-be-a-json-object")
    if process.returncode and summary.get("result") == "finance-comparison-refused":
        report["worker_failure"] = {
            key: summary[key] for key in ("stage", "reason") if isinstance(summary.get(key), str)
            and re.fullmatch(r"[a-zA-Z0-9_ \\-]{1,200}", summary[key])
        }
    need(process.returncode == 0 and summary.get("result") == "finance-comparison-completed"
         and summary.get("release") == options.release and summary.get("as_of_utc") == options.as_of_utc
         and summary.get("snapshot_sha256") == options.snapshot_sha256, "worker-rehearsal-failed")
    report["rehearsal"] = summary


def approved_policy(path: Path = POLICY) -> dict:
    # The administrator sets the only permitted release, executable packet and other inputs.
    # The nightly account can request a dated snapshot, never a new executable or manifest.
    for directory in reversed(path.parents):
        info = directory.lstat()
        need(stat.S_ISDIR(info.st_mode) and info.st_uid == 0 and info.st_mode & 0o022 == 0,
             "policy-directory-must-be-protected")
    with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), "rb") as source:
        info = os.fstat(source.fileno())
        need(stat.S_ISREG(info.st_mode) and info.st_uid == 0 and info.st_mode & 0o022 == 0
             and 0 < info.st_size <= 8192, "invalid-protected-finance-policy")
        policy = json.load(source)
    keys = {"release", "schema_sha256", "packet", "packet_sha256", "approved_exceptions",
            "exceptions_sha256", "vendor_archive", "vendor_archive_sha256"}
    need(isinstance(policy, dict) and set(policy) == keys
         and all(isinstance(v, str) for v in policy.values())
         and re.fullmatch(r"[a-f0-9]{40}", policy["release"])
         and all(re.fullmatch(r"[a-f0-9]{64}", v) for k, v in policy.items() if k.endswith("_sha256")),
         "invalid-finance-policy-identities")
    for field in ("packet", "approved_exceptions", "vendor_archive"):
        value = Path(policy[field])
        need(value.is_absolute() and value.is_relative_to(HOME) and value.resolve(strict=True) == value,
             "invalid-finance-policy-path")
        policy[field] = value
    return policy


def durable_directory(path: Path):
    fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def staging_state(root: Path) -> Path:
    """The only durable slot is created before delivery and removed after the unit is gone."""
    need(root.is_absolute() and root.resolve(strict=True) == root, "invalid-finance-staging-root")
    for parent in (root, *root.parents):
        info = parent.lstat()
        need(stat.S_ISDIR(info.st_mode) and info.st_uid == 0 and info.st_mode & 0o022 == 0,
             "unprotected-finance-staging-root")
    need(stat.S_IMODE(root.stat().st_mode) == 0o700 and shutil.rmtree.avoids_symlink_attacks,
         "unsafe-finance-staging-root")
    need(all(p.name == STAGE_NAME for p in root.iterdir()), "unknown-finance-staging-entry")
    return root / STAGE_NAME


def unit_absent():
    info = unit_state(UNIT)
    system_slice = Path("/sys/fs/cgroup/system.slice")
    return (info.get("LoadState") == "not-found" and info.get("ActiveState") == "inactive"
            and system_slice.is_dir() and not os.path.lexists(system_slice / UNIT))


def ensure_no_legacy_stage(legacy_root: Path):
    for entry in legacy_root.glob("repro-private-finance-*"):
        info = entry.lstat()
        need(not (info.st_uid == 0 and stat.S_ISDIR(info.st_mode)), "legacy-private-stage-needs-inspection")


def reserve_stage(root: Path) -> Path:
    stage = staging_state(root)
    need(not os.path.lexists(stage), "previous-finance-stage-needs-recovery")
    need(unit_absent(), "previous-finance-unit-needs-inspection")
    stage.mkdir(mode=0o700)
    durable_directory(root)
    return stage


def remove_stage(root: Path, mountinfo: Path = Path("/proc/self/mountinfo")):
    stage = staging_state(root)
    need(unit_absent(), "finance-unit-or-cgroup-still-present")
    if not os.path.lexists(stage):
        return
    info = stage.lstat()
    need(stat.S_ISDIR(info.st_mode) and info.st_uid == 0 and stat.S_IMODE(info.st_mode) == 0o700
         and info.st_dev == root.stat().st_dev, "unrecognized-finance-stage")
    for entry in stage.iterdir():
        child = entry.lstat()
        mode = stat.S_IMODE(child.st_mode)
        known = (
            entry.name == "input" and stat.S_ISDIR(child.st_mode) and child.st_uid == 0 and mode in (0o700, 0o550)
            or entry.name == "work" and stat.S_ISDIR(child.st_mode) and child.st_uid in (0, FIXTURE_UID) and mode == 0o700
            or entry.name == "worker.stdout" and stat.S_ISREG(child.st_mode) and child.st_uid == 0
            and child.st_nlink == 1 and mode == 0o600
        )
        need(known, "unknown-finance-stage-content")
    # Refuse every descendant mount, including same-device bind mounts. Mountinfo encodes spaces and backslashes.
    entries = mountinfo.read_text().splitlines()
    need(bool(entries), "missing-mount-inventory")
    for line in entries:
        fields = line.split()
        need(len(fields) >= 10 and "-" in fields, "invalid-mount-inventory")
        mount = Path(re.sub(r"\\([0-7]{3})", lambda item: chr(int(item[1], 8)), fields[4]))
        need(not mount.is_relative_to(stage), "mounted-finance-stage-needs-inspection")
    shutil.rmtree(stage)
    durable_directory(root)
    need(not os.path.lexists(stage), "finance-stage-not-removed")


def main() -> dict:
    if sys.argv[1:] == ["--recover"]:
        need(os.geteuid() == 0, "administrator-identity-required")
        ensure_no_legacy_stage(Path("/var/tmp"))
        remove_stage(STAGE_PARENT)
        return {"status": "recovered", "scope": "private-finance-cleanup"}
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument("--snapshot", type=Path, required=True)
    cli.add_argument("--snapshot-sha256", required=True)
    cli.add_argument("--release", required=True)
    cli.add_argument("--as-of-utc", required=True)
    options = cli.parse_args()
    need(sys.platform == "linux" and os.getuid() == 0 and os.geteuid() == 0 and
         os.environ.get("SUDO_UID") == str(AUDIT_UID) and os.environ.get("SUDO_USER") == "maverick",
         "approved-maverick-sudo-invocation-required")
    policy = approved_policy()
    need(policy["release"] == options.release and re.fullmatch(r"[a-f0-9]{64}", options.snapshot_sha256),
         "unexpected-candidate-or-snapshot")
    for field, value in policy.items():
        setattr(options, field, value)
    snapshot = options.snapshot
    capture = datetime.strptime(options.as_of_utc, "%Y-%m-%dT%H:%M:%SZ")
    need(capture.strftime("%Y-%m-%dT%H:%M:%SZ") == options.as_of_utc
         and snapshot.parent.parent == STATE_DIR and snapshot.name == "snapshot.sqlite"
         and re.fullmatch(r"[0-9]{4}-[0-9]{2}-[0-9]{2}", snapshot.parent.name)
         and not any(os.path.lexists(str(snapshot) + ending) for ending in ("-wal", "-shm", "-journal")),
         "approved-standalone-nightly-snapshot-required")
    need(available_fixture_identity(), "restricted-fixture-account-unavailable-or-in-use")
    need(Path("/sys/fs/cgroup/cgroup.controllers").is_file() and
         Path("/proc/sys/kernel/yama/ptrace_scope").read_text().strip() in {"1", "2", "3"},
         "required-cgroup-or-application-tracing-containment-unavailable")
    ensure_no_legacy_stage(Path("/var/tmp"))
    need(not os.path.lexists(staging_state(STAGE_PARENT)), "previous-finance-stage-needs-recovery")
    need(shutil.disk_usage(STAGE_PARENT).free >= 3 * snapshot.stat().st_size + 3 * GIB,
         "insufficient-private-staging-capacity")
    native = NATIVE_BIN.stat()
    need(NATIVE_BIN.resolve(strict=True) == NATIVE_BIN and native.st_uid == 0 and
         native.st_mode & 0o022 == 0 and stat.S_ISREG(native.st_mode) and os.access(NATIVE_BIN, os.X_OK),
         "reviewed-native-runtime-unavailable")
    incumbent, candidate = unit_state("mysql.service"), unit_state("repro-mysql84-native.service")
    need(incumbent.get("ActiveState") == "active" and incumbent.get("InvocationID") and
         candidate.get("ActiveState") == "inactive", "unexpected-production-database-service-state")

    os.umask(0o077)
    stage = reserve_stage(STAGE_PARENT)
    unit = UNIT
    report = {"status": "failed", "scope": "private-finance-rehearsal",
              "snapshot_sha256": options.snapshot_sha256, "worker_packet_sha256": options.packet_sha256,
              "vendor_archive_sha256": options.vendor_archive_sha256, "exceptions_sha256": options.exceptions_sha256}
    launched = False
    try:
        need(unit_state(unit).get("LoadState") == "not-found", "fixture-unit-name-collision")
        inputs, work = stage / "input", stage / "work"
        inputs.mkdir(mode=0o700)
        work.mkdir(mode=0o700)
        os.chown(work, FIXTURE_UID, FIXTURE_UID)
        extract_code(options.packet, options.packet_sha256, inputs)
        os.chown(inputs, 0, FIXTURE_UID)
        inputs.chmod(0o550)
        need(available_fixture_identity(), "restricted-fixture-account-became-busy")
        launched = True
        execute_unit(unit, stage, options, report)
        report["status"] = "passed"
    except Refused as error:
        report["reason"] = str(error)
    except (OSError, ValueError, KeyError, tarfile.TarError, subprocess.SubprocessError, KeyboardInterrupt) as error:
        report["reason"] = type(error).__name__
    finally:
        collected = (not launched or cleanup_unit(unit)) and unit_absent()
        report["transient_unit_removed"] = collected
        if collected:
            remove_stage(STAGE_PARENT)
        report["private_scratch_removed"] = not os.path.lexists(stage)
        report["production_database_services_unchanged"] = (
            unit_state("mysql.service").get("InvocationID") == incumbent["InvocationID"] and
            unit_state("repro-mysql84-native.service").get("ActiveState") == candidate["ActiveState"]
        )
        if not all(report[key] for key in ("transient_unit_removed", "private_scratch_removed", "production_database_services_unchanged")):
            report["status"] = "failed"
    return report


def interrupted(_number, _frame):
    raise KeyboardInterrupt


@contextmanager
def exclusive_sandbox(path: Path):
    """Keep simultaneous requests from sharing the fixture identity during admission or cleanup."""
    need(os.geteuid() == 0, "administrator-identity-required")
    with os.fdopen(os.open(path, os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW | os.O_CLOEXEC, 0o600), "rb+") as lock:
        info = os.fstat(lock.fileno())
        need(stat.S_ISREG(info.st_mode) and info.st_uid == 0 and info.st_nlink == 1
             and stat.S_IMODE(info.st_mode) == 0o600, "invalid-finance-lock")
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise Refused("another-finance-sandbox-is-running") from None
        yield


if __name__ == "__main__":
    signal.signal(signal.SIGHUP, interrupted)
    signal.signal(signal.SIGTERM, interrupted)
    try:
        with exclusive_sandbox(Path("/run/repro-nightly-finance.lock")):
            receipt = main()
    except Refused as error:
        receipt = {"status": "refused", "reason": str(error)}
    except (OSError, ValueError, KeyError, subprocess.SubprocessError, KeyboardInterrupt) as error:
        receipt = {"status": "refused", "reason": type(error).__name__}
    print("REPRO_PRIVATE_FINANCE_RECEIPT=" + json.dumps(receipt, sort_keys=True), flush=True)
    sys.exit(0 if receipt["status"] in ("passed", "recovered") else 1)
