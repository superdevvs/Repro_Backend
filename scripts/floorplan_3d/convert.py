"""Offline 3D Plan converter CLI. Inputs and output are local staged paths."""
from __future__ import annotations

import argparse
import json
import math
import sys
import zipfile
from pathlib import Path

from geometry import (
    MAX_FLOORS, MAX_INPUT_BYTES, MAX_METADATA_BYTES, MAX_OUTPUT_BYTES,
    InvalidSource, UnsupportedSource, metadata_floors,
)


def bound_file(path, max_bytes):
    if not path.is_file():
        raise OSError("missing staged file")
    size = path.stat().st_size
    if not 0 < size <= max_bytes:
        raise InvalidSource("input-file-size-limit")
    return size


def source_format(path):
    with path.open("rb") as handle:
        header = handle.read(1024)
    if header.startswith(b"%PDF-"):
        return "pdf"
    if header.startswith(b"PK\x03\x04"):
        return "svg"
    if header.removeprefix(b"\xef\xbb\xbf").lstrip().startswith(b"<"):
        return "svg"
    raise UnsupportedSource("unsupported-source-format")


def invalid_constant(_):
    raise InvalidSource("invalid-metadata-number")


def finite_float(value):
    number = float(value)
    if not math.isfinite(number):
        raise InvalidSource("invalid-metadata-number")
    return number


def run(options):
    if len(options.input) > MAX_FLOORS * 2:
        raise InvalidSource("input-file-count-limit")
    if sum(bound_file(path, MAX_INPUT_BYTES) for path in options.input) > 2 * MAX_INPUT_BYTES:
        raise InvalidSource("combined-file-size-limit")
    metadata = None
    if options.metadata:
        bound_file(options.metadata, MAX_METADATA_BYTES)
        metadata = json.loads(
            options.metadata.read_text(encoding="utf-8-sig"),
            parse_constant=invalid_constant, parse_float=finite_float,
        )
    floors = metadata_floors(metadata)
    formats = {source_format(path) for path in options.input}
    if formats == {"pdf"} and len(options.input) == 1:
        from pdf_vector import convert_pdf

        model = convert_pdf(options.input[0], floors)
    elif formats == {"svg"}:
        from svg_vector import convert_svg

        model = convert_svg(options.input, floors)
    else:
        raise UnsupportedSource("ambiguous-source-set")
    payload = json.dumps(model, ensure_ascii=False, allow_nan=False, separators=(",", ":")).encode("utf-8")
    if len(payload) > MAX_OUTPUT_BYTES:
        raise InvalidSource("output-size-limit")
    options.output.write_bytes(payload)


def limit_process():
    """Apply additional native parser bounds on the Linux worker process."""
    try:
        import resource
    except ImportError:
        return
    limits = (
        (resource.RLIMIT_AS, 512 * 1024 * 1024),
        (resource.RLIMIT_CPU, 35),
        (resource.RLIMIT_FSIZE, MAX_OUTPUT_BYTES),
        (resource.RLIMIT_CORE, 0),
    )
    for kind, maximum in limits:
        soft, hard = resource.getrlimit(kind)
        if hard != resource.RLIM_INFINITY:
            maximum = min(maximum, hard)
        if soft != resource.RLIM_INFINITY:
            maximum = min(maximum, soft)
        resource.setrlimit(kind, (maximum, maximum))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--input", type=Path, action="append", required=True)
    parser.add_argument("--metadata", type=Path)
    parser.add_argument("--output", type=Path, required=True)
    options = parser.parse_args()
    try:
        limit_process()
        run(options)
    except UnsupportedSource:
        print("unsupported-floorplan", file=sys.stderr)
        return 2
    except (InvalidSource, UnicodeError, zipfile.BadZipFile, ValueError, OverflowError):
        print("invalid-floorplan-geometry", file=sys.stderr)
        return 3
    except (ImportError, OSError):
        print("floorplan-runtime-unavailable", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
