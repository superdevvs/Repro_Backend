"""Synthetic conversion fixtures. No customer floor plan or provider credential is used."""
from __future__ import annotations

import json
import subprocess
import sys
import tempfile
import unittest
import zipfile
from pathlib import Path

from geometry import UnsupportedSource, metadata_floors

CLI = Path(__file__).with_name("convert.py")
SVG = """<svg xmlns="http://www.w3.org/2000/svg" id="floor1" class="floor">
  <g id="rooms">
    <g id="room1" class="room living"><polygon points="0,0 3000,0 3000,4000 0,4000"/></g>
    <g id="room2" class="room kitchen"><polygon points="0,4000 3000,4000 3000,8000 0,8000"/></g>
  </g>
  <g id="walls"><polygon points="0,0 3000,0 3000,140 0,140"/><polygon points="0,0 140,0 140,8000 0,8000"/></g>
  <g id="structural-objects"><g class="door" id="door1"><rect class="door-rect" x="200" y="0" width="850" height="140"/></g></g>
  <g id="objectlines"><path d="M 240,240 L 600,240 L 600,600 Z"/></g>
</svg>"""
METADATA = {
    "floors": [{
        "id": 1, "name": "MAIN FLOOR", "finishedArea": 24_000_000,
        "rooms": [
            {"id": 1, "area": 12_000_000, "wallSegments": [{"height": 2630}]},
            {"id": 2, "area": 12_000_000},
        ],
    }],
}


def sample_pdf(floor_titles=("Main Floor",), imperial=True, vectors=True):
    """Write a minimal PDF in memory with synthetic, positioned provider-style text."""
    def text(x, y, message, size):
        return f"BT /F1 {size} Tf {x} {y} Td ({message}) Tj ET"

    data = {}

    def add(identifier, content):
        data[identifier] = content.encode("ascii")

    add(1, "<< /Type /Catalog /Pages 2 0 R >>")
    refs = " ".join(f"{4 + 2 * i} 0 R" for i in range(len(floor_titles)))
    add(2, f"<< /Type /Pages /Kids [{refs}] /Count {len(floor_titles)} >>")
    add(3, "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>")
    for i, floor in enumerate(floor_titles):
        page = 4 + i * 2
        add(page, f"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 792 612] /Resources << /Font << /F1 3 0 R >> >> /Contents {page + 1} 0 R >>")
        paths = ["0 0 0 rg"]
        if vectors:
            for row in range(2):
                for col in range(6):
                    paths.append(f"{120 + 36 * col} {245 + row * 120} 30 4 re")
            paths.append("f*")
            paths.append("0.309804 0.690196 0.886275 rg 126 245 20 4 re f")
        unit = "sq ft" if imperial else "m2"
        lines = [
            " ".join(paths),
            "0 0 0 rg",
            text(300, 572, "Synthetic Plan", 12),
            text(305, 550, f"{floor} Finished Area 258.33 {unit}", 10),
            text(200, 300, "LIVING", 10),
            text(193, 287, "12' x 10'", 8),
            text(36, 41, "0      5      10", 11),
            text(25, 23, "White regions are excluded from total floor area in iGUIDE floor plans", 8),
        ]
        body = "\n".join(lines)
        add(page + 1, f"<< /Length {len(body)} >>\nstream\n{body}\nendstream")
    pdf = bytearray(b"%PDF-1.4\n")
    offsets = []
    for key, value in sorted(data.items()):
        offsets.append(len(pdf))
        pdf.extend(f"{key} 0 obj\n".encode("ascii") + value + b"\nendobj\n")
    xref = len(pdf)
    pdf.extend(f"xref\n0 {len(offsets)+1}\n0000000000 65535 f \n".encode("ascii"))
    for offset in offsets:
        pdf.extend(f"{offset:010} 00000 n \n".encode("ascii"))
    pdf.extend(f"trailer\n<< /Root 1 0 R /Size {len(offsets)+1} >>\nstartxref\n{xref}\n%%EOF\n".encode("ascii"))
    return bytes(pdf)


class ConversionTest(unittest.TestCase):
    def setUp(self):
        self.workspace = tempfile.TemporaryDirectory()
        self.addCleanup(self.workspace.cleanup)
        self.path = Path(self.workspace.name)
        self.output = self.path / "output.json"

    def put(self, name, data):
        path = self.path / name
        if isinstance(data, str):
            data = data.encode("utf-8")
        path.write_bytes(data)
        return path

    def convert(self, *inputs, metadata=None):
        args = [sys.executable, str(CLI)]
        for file in inputs:
            args.extend(("--input", str(file)))
        if metadata is not None:
            args.extend(("--metadata", str(self.put("metadata.json", json.dumps(metadata)))))
        return subprocess.run([*args, "--output", str(self.output)], capture_output=True, text=True, timeout=10)

    def test_portable_model_from_native_svg(self):
        path = self.put("floor.svg", SVG)
        result = self.convert(path, metadata=METADATA)
        self.assertEqual(result.returncode, 0, result.stderr)
        model = json.loads(self.output.read_text(encoding="utf-8"))
        self.assertEqual(model["schemaVersion"], 1)
        self.assertEqual(set(model["scale"]), {"unit", "method"})
        self.assertEqual(model["defaultFloorId"], "1")
        self.assertFalse(model["alignmentVerified"])
        floor = model["floors"][0]
        self.assertEqual(floor["heightMeters"], 2.63)
        self.assertTrue(floor["heightEstimated"])
        self.assertEqual(floor["rooms"][0]["polygon"][2], [3, 4])
        self.assertEqual(floor["openings"][0]["kind"], "door")
        self.assertEqual(floor["details"][0]["kind"], "object-line")

    def test_pdf_readout_comes_from_vectors_and_printed_scale(self):
        result = self.convert(self.put("floor.pdf", sample_pdf()))
        self.assertEqual(result.returncode, 0, result.stderr)
        model = json.loads(self.output.read_text(encoding="utf-8"))
        self.assertEqual(model["sourceType"], "iguide-vector-pdf")
        floor = model["floors"][0]
        self.assertEqual(floor["name"], "Main Floor")
        self.assertEqual(floor["areaSqft"], 258.33)
        self.assertEqual(floor["openings"][0]["kind"], "window")
        self.assertEqual(floor["labels"][0]["dimensions"], "12' x 10'")

    def test_unsupported_cases_never_publish_output(self):
        for label, source, metadata in (
            ("pdf_without_paths", sample_pdf(vectors=False), None),
            ("pdf_duplicate_floor", sample_pdf(("Main Floor", "Main Floor")), None),
            ("pdf_metric", sample_pdf(imperial=False), None),
            ("missing_provider_svg_metadata", SVG, None),
            ("nonmatching_provider_pdf", sample_pdf(), {"floors": [{"id": 1, "name": "Other Floor"}]}),
            ("unsupported_raster_file", b"\x89PNG\r\n\x1a\n", None),
        ):
            with self.subTest(label):
                result = self.convert(self.put("data.bin", source), metadata=metadata)
                self.assertEqual(result.returncode, 2, result.stderr)
                self.assertFalse(self.output.exists())

    def test_svg_active_content_and_bad_archive_fail_closed(self):
        for asset in (
            SVG.replace("</svg>", "<script>unsafe</script></svg>"),
            SVG.replace("</svg>", '<use href="https://example.invalid/shape"/></svg>'),
            '<!DOCTYPE svg [<!ENTITY x "abc">]>' + SVG,
        ):
            result = self.convert(self.put("floor.svg", asset), metadata=METADATA)
            self.assertEqual(result.returncode, 3, result.stderr)
            self.assertFalse(self.output.exists())
        zip_path = self.path / "floor.zip"
        with zipfile.ZipFile(zip_path, "w") as archive:
            archive.writestr("../floor_imperial_en_1.svg", SVG)
        self.assertEqual(self.convert(zip_path, metadata=METADATA).returncode, 3)

    def test_multiple_buildings_are_unsupported(self):
        with self.assertRaises(UnsupportedSource):
            metadata_floors({"buildings": [METADATA, METADATA]})


if __name__ == "__main__":
    unittest.main()
