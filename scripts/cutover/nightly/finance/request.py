"""Request the administrator-installed finance sandbox for one dated nightly capture."""
import argparse
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile


SUPERVISOR = "/opt/repro-nightly-finance/supervisor.py"
PREFIX = "REPRO_PRIVATE_FINANCE_RECEIPT="


def execute(snapshot, snapshot_sha256, release, as_of_utc, output):
    if (os.geteuid() == 0 or snapshot.name != "snapshot.sqlite"
            or output != snapshot.with_name("finance-receipt-private.json")
            or snapshot.resolve(strict=True) != snapshot or os.path.lexists(output)):
        raise ValueError("invalid nightly finance paths or identity")
    result = subprocess.run(
        ["/usr/bin/sudo", "-n", "--", "/usr/bin/python3", "-I", "-S", "-B", SUPERVISOR,
         "--snapshot", str(snapshot), "--snapshot-sha256", snapshot_sha256,
         "--release", release, "--as-of-utc", as_of_utc],
        cwd=output.parent, env={"PATH": "/usr/bin:/bin", "LC_ALL": "C.UTF-8"},
        stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=4100)
    lines = [line[len(PREFIX):] for line in result.stdout.decode("utf-8").splitlines() if line.startswith(PREFIX)]
    if result.returncode or len(lines) != 1:
        raise ValueError("administrator finance sandbox did not complete")
    receipt = json.loads(lines[0])
    if not isinstance(receipt, dict) or not isinstance(receipt.get("rehearsal"), dict):
        raise ValueError("invalid administrator finance receipt")
    rehearsal = receipt.get("rehearsal", {})
    if (receipt.get("status") != "passed" or receipt.get("snapshot_sha256") != snapshot_sha256
            or rehearsal.get("release") != release or rehearsal.get("as_of_utc") != as_of_utc
            or rehearsal.get("snapshot_sha256") != snapshot_sha256):
        raise ValueError("administrator finance receipt does not match this run")
    with tempfile.NamedTemporaryFile(dir=output.parent, delete=False) as pending:
        private_path = Path(pending.name)
    try:
        with private_path.open("wb") as stream:
            stream.write((json.dumps(receipt, sort_keys=True) + "\n").encode("utf-8"))
            stream.flush()
            os.fsync(stream.fileno())
        os.link(private_path, output)
    finally:
        private_path.unlink(missing_ok=True)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    for flag in ("snapshot", "output"):
        parser.add_argument("--" + flag, type=Path, required=True)
    for flag in ("snapshot-sha256", "release", "as-of-utc"):
        parser.add_argument("--" + flag, required=True)
    try:
        execute(**vars(parser.parse_args()))
    except (ValueError, OSError, subprocess.SubprocessError) as error:
        sys.exit("finance request refused: " + type(error).__name__)
    print('{"result":"finance-receipt-written"}')
