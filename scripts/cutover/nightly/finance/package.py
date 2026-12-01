"""Build an offline worker packet from an exact local Git commit and the reviewed PyMySQL wheel."""
import argparse
import hashlib
import io
import json
import os
from pathlib import Path
import re
import subprocess
import tarfile


WHEEL_SHA256 = "e6b1d89711dd51f8f74b1631fe08f039e7d76cf67a42a323d3178f0f25762ed9"
SOURCE_PATHS = ("app", "artisan", "bootstrap", "composer.json", "composer.lock", "config", "database",
                "lang", "resources", "routes", "scripts/mysql")
HERE = Path(__file__).resolve().parent


def build(repo, release, wheel, output):
    if not re.fullmatch(r"[a-f0-9]{40}", release):
        raise ValueError("Use the full reviewed application commit")
    files = {name: (HERE / name).read_bytes() for name in ("worker.py", "finance-probe.php")}
    files["pymysql.whl"] = wheel.read_bytes()
    if hashlib.sha256(files["pymysql.whl"]).hexdigest() != WHEEL_SHA256:
        raise ValueError("Review the PyMySQL wheel")
    tracked = set(subprocess.check_output(["git", "-C", str(repo), "ls-tree", "--name-only", release],
                                          text=True).splitlines())
    source = subprocess.check_output(["git", "-C", str(repo), "archive", "--format=tar.gz", release, "--",
                                      *(name for name in SOURCE_PATHS if name in tracked or name == "scripts/mysql")])
    with tarfile.open(fileobj=io.BytesIO(source), mode="r:gz") as archive:
        if archive.pax_headers.get("comment") != release:
            raise ValueError("Git archive identity differs")
    files["app-source.tar.gz"] = source
    files["app-source.json"] = json.dumps({"release": release, "sha256": hashlib.sha256(source).hexdigest()}).encode()
    with output.open("xb") as stream:
        if os.name == "posix":
            os.fchmod(stream.fileno(), 0o600)
        with tarfile.open(fileobj=stream, mode="w:gz") as packet:
            for name, contents in files.items():
                entry = tarfile.TarInfo(name)
                entry.mode, entry.size = 0o400, len(contents)
                packet.addfile(entry, io.BytesIO(contents))
    return {"release": release, "packet_sha256": hashlib.sha256(output.read_bytes()).hexdigest()}


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    for argument in ("repo", "wheel", "output"):
        parser.add_argument("--" + argument, type=Path, required=True)
    parser.add_argument("--release", required=True)
    print(json.dumps(build(**vars(parser.parse_args())), sort_keys=True))
