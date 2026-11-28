"""Run the applicant probe from a private copy of the reviewed application and its production dependencies."""
import argparse
from contextlib import redirect_stdout
from hashlib import file_digest
import importlib.util
import io
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tarfile
import tempfile
from types import SimpleNamespace

worker_path = Path(__file__).resolve().with_name("finance") / "worker.py"
spec = importlib.util.spec_from_file_location("reviewed_finance_worker", worker_path)
worker = importlib.util.module_from_spec(spec)
spec.loader.exec_module(worker)

EXPECTED = {"app-source.tar.gz", "app-source.json", "pymysql.whl", "worker.py", "finance-probe.php"}


def stage_packet(packet, expected, tools):
    with packet.open("rb") as stream:
        worker.need(file_digest(stream, "sha256").hexdigest() == expected, "applicant-packet-differs")
        stream.seek(0)
        with tarfile.open(fileobj=stream, mode="r:gz") as archive:
            seen = set()
            total = 0
            for entry in archive:
                total += entry.size
                worker.need(entry.name in EXPECTED and entry.name not in seen and entry.isfile()
                            and 0 <= entry.size <= 200_000_000 and total <= 250_000_000, "applicant-packet-layout")
                seen.add(entry.name)
                # Use the candidate's trusted preparation code. Only its data inputs leave the packet.
                if entry.name in {"app-source.tar.gz", "app-source.json", "pymysql.whl"}:
                    with archive.extractfile(entry) as source, (tools/entry.name).open("xb") as output:
                        shutil.copyfileobj(source, output)
            worker.need(seen == EXPECTED, "applicant-packet-incomplete")
        stream.seek(0)
        worker.need(file_digest(stream, "sha256").hexdigest() == expected, "applicant-packet-changed")


def execute(options):
    os.umask(0o077)
    work = options.credentials.parent
    worker.need(work.resolve(strict=True) == work and options.credentials.name == "compare.json"
                and re.fullmatch(r"[a-f0-9]{40}", options.release)
                and all(re.fullmatch(r"[a-f0-9]{64}", value) for value in
                        (options.packet_sha256, options.vendor_sha256, options.composer_lock_sha256)),
                "applicant-runtime-inputs")
    with tempfile.TemporaryDirectory(dir=work, prefix="applicant-release-") as scratch:
        private = Path(scratch)
        tools = private/"inputs"
        tools.mkdir(mode=0o700)
        stage_packet(options.packet, options.packet_sha256, tools)
        # Keep the exact bytes subsequently extracted in this private directory.
        vendor = private/"vendor.tar.gz"
        with options.vendor.open("rb") as source, vendor.open("xb") as output:
            worker.need(0 < os.fstat(source.fileno()).st_size <= 275_000_000, "applicant-vendor-size")
            shutil.copyfileobj(source, output)
        with redirect_stdout(io.StringIO()):
            project = worker.prepare_app(SimpleNamespace(tools=tools, vendor_archive=vendor, release=options.release,
                                         vendor_sha256=options.vendor_sha256), private)
        worker.need(worker.sha(project/"composer.lock") == options.composer_lock_sha256, "applicant-lock-differs")
        args = [options.php, "-d", "display_errors=0", "-d", "log_errors=0",
                str(project/"scripts/mysql/verify-crm-applicant-access.php")]
        for name in ("credentials", "expected_server_uuid", "private_root", "key_file", "allow_user_id",
                     "deny_user_id", "composer_lock_sha256"):
            args.append("--"+name.replace("_", "-")+"="+str(getattr(options, name)))
        result = subprocess.run(args, capture_output=True, text=True, timeout=1600, check=False)
        worker.need(result.returncode == 0, "applicant-application-refused")
        access = json.loads(result.stdout)
        worker.need(access.get("result") == "applicant-downloads-verified", "applicant-response-invalid")
        access["dependencies"] = {"release": options.release, "packet_sha256": options.packet_sha256,
                                  "vendor_sha256": options.vendor_sha256, "composer_lock_sha256": options.composer_lock_sha256}
    return access


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("packet", "vendor", "credentials", "private-root", "key-file"):
        parser.add_argument("--"+name, type=Path, required=True)
    for name in ("packet-sha256", "vendor-sha256", "composer-lock-sha256", "release", "php", "expected-server-uuid",
                 "allow-user-id", "deny-user-id"):
        parser.add_argument("--"+name, required=True)
    try:
        print(json.dumps(execute(parser.parse_args())))
    except (worker.Refused, OSError, ValueError, KeyError, TypeError, tarfile.TarError, subprocess.SubprocessError):
        print(json.dumps({"result":"refused","reason":"applicant-runtime-or-application-refused"}))
        sys.exit(1)
