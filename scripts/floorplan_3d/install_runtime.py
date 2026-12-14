"""Install the pinned Linux PDFium wheel for the unprivileged 3D Plan runner."""

from __future__ import annotations

import argparse
import errno
import grp
import hashlib
import os
import platform
import tempfile
from pathlib import Path
from zipfile import ZipFile


VERSION = "5.15.2"
WHEEL_NAME = f"pypdfium2-{VERSION}-py3-none-manylinux_2_17_x86_64.manylinux2014_x86_64.whl"
WHEEL_SHA256 = "dc31aea5b0fb9fefc9b537a65f4113980b2c40798445736a7e6565bc85161e37"


def set_access(path: Path, group: int, mode: int) -> None:
    os.chown(path, -1, group, follow_symlinks=False)
    path.chmod(mode)


def install(wheel: Path, group: int) -> Path:
    if platform.system() != "Linux" or platform.machine() != "x86_64":
        raise ValueError("This installer requires Linux x86_64.")
    if wheel.name != WHEEL_NAME:
        raise ValueError("The PDFium wheel does not match the pinned release.")
    with wheel.open("rb") as stream:
        if hashlib.file_digest(stream, "sha256").hexdigest() != WHEEL_SHA256:
            raise ValueError("The PDFium wheel does not match the pinned release.")

    root = Path.home() / "repro-floorplan-runtime"
    root.mkdir(mode=0o750, exist_ok=True)
    if root.is_symlink() or not root.is_dir() or root.stat().st_uid != os.getuid():
        raise ValueError("The runtime directory must belong to the deployment user.")
    set_access(root, group, 0o750)
    destination = root / VERSION

    with ZipFile(wheel) as package:
        if destination.is_symlink():
            raise ValueError("The runtime destination must be a regular directory.")
        if destination.exists():
            verify_installed(package, destination, group)
            return destination

        with tempfile.TemporaryDirectory(prefix=".install-", dir=root) as staging:
            directory = Path(staging)
            package.extractall(directory)
            for path in directory.rglob("*"):
                set_access(path, group, 0o750 if path.is_dir() else 0o640)
            set_access(directory, group, 0o750)
            try:
                directory.rename(destination)
            except OSError as error:
                if error.errno not in {errno.EEXIST, errno.ENOTEMPTY}:
                    raise
                verify_installed(package, destination, group)

    return destination


def verify_installed(package: ZipFile, destination: Path, group: int) -> None:
    paths = [destination, *destination.rglob("*")]
    for path in paths:
        stat = path.lstat()
        if path.is_symlink() or stat.st_uid != os.getuid() or stat.st_gid != group or stat.st_mode & 0o022:
            raise ValueError("The installed runtime is not protected.")
    expected = {member.filename for member in package.infolist() if not member.is_dir()}
    installed = {path.relative_to(destination).as_posix() for path in paths if path.is_file()}
    if installed != expected or any((destination / path).read_bytes() != package.read(path) for path in expected):
        raise ValueError("The installed runtime differs from the pinned wheel.")


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("wheel", type=Path)
    parser.add_argument("--group", default="www-data")
    options = parser.parse_args()
    try:
        print(install(options.wheel, grp.getgrnam(options.group).gr_gid))
    except (OSError, ValueError, KeyError) as error:
        parser.exit(1, f"{error}\n")


if __name__ == "__main__":
    main()
