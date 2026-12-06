"""Recognize individual imperial iGUIDE sheets and read their PDFium vectors."""
from __future__ import annotations

import ctypes
import math
import re
from contextlib import closing
from dataclasses import dataclass
from statistics import median

import pypdfium2 as pdfium
import pypdfium2.raw as raw

from geometry import (
    MAX_FLOORS, SQUARE_MM_PER_SQUARE_FOOT, InvalidSource, UnsupportedSource,
    format_model, normalized_floor_name, polygon_area, title_floor,
)
from svg_vector import group_solids, point_in_polygon

WINDOW = (79, 176, 226)
DOOR = (223, 223, 223)
BLACK = (0, 0, 0)
FOOTER = "White regions are excluded from total floor area in iGUIDE floor plans"
FLOOR_HEADING = re.compile(r"^(.{2,48}?)\s+Finished Area\s+([\d,]+(?:\.\d{1,3})?)\s+sq\s*ft$", re.I)
SUMMARY_HEADING = re.compile(r".+?:\s*Above Grade Finished Area\s+([\d,]+(?:\.\d{1,3})?)\s+sq\s*ft", re.I)
GRADE_TOTAL = re.compile(r"(Above|Below) Grade Finished Area:\s*(N/A|[\d,]+(?:\.\d{1,3})?\s+sq\s*ft)", re.I)
ROOM_TOKENS = re.compile(
    r"(?:BED(?:ROOM)?|PRIMARY|LIVING|DINING|FAMILY|KITCHEN|BREAKFAST|BATH(?:ROOM)?|HALL(?:WAY)?|OFFICE|"
    r"FOYER|GARAGE|CLO(?:SET)?|UTILITY|PANTRY|DECK|PORCH|LAUNDRY|LNDRY|LNDY|REC(?: ROOM)?|STORAGE|"
    r"UNFINISHED|BONUS|STUDY|MUDROOM|MECHANICAL|FLEX|TERRACE|BALCONY|DEN)(?: \d+)?\Z", re.I,
)
DIMENSIONS = re.compile(r"\d+\s*['\u2032](?:\s*\d+\s*[\"\u2033])?\s*[x\u00d7]\s*\d+\s*['\u2032](?:\s*\d+\s*[\"\u2033])?", re.I)
MAX_PATH_SEGMENTS = 80_000
MAX_PAGE_CHARS = 50_000


@dataclass
class Rect:
    x0: float
    y0: float
    x1: float
    y1: float

    @property
    def center(self):
        return ((self.x0 + self.x1) / 2, (self.y0 + self.y1) / 2)

    @property
    def width(self):
        return self.x1 - self.x0

    @property
    def height(self):
        return self.y1 - self.y0

    def contains(self, other):
        return self.x0 <= other.x0 and self.y0 <= other.y0 and self.x1 >= other.x1 and self.y1 >= other.y1

    def contains_point(self, point):
        x, y = point
        return self.x0 <= x <= self.x1 and self.y0 <= y <= self.y1


@dataclass
class TextLine:
    text: str
    glyphs: list

    def bounds(self, start=0, end=None):
        return merge_bounds([box for box in self.glyphs[start:end] if box is not None])


@dataclass
class Subpath:
    points: list
    closed: bool
    curved: bool


@dataclass
class Drawing:
    rect: Rect
    fill: tuple | None
    stroke: tuple | None
    paths: list
    source_segments: int


def merge_bounds(rects):
    return Rect(min(r.x0 for r in rects), min(r.y0 for r in rects), max(r.x1 for r in rects), max(r.y1 for r in rects))


def char_line(chars, glyphs):
    text = "".join(chars)
    trimmed = text.strip()
    left = len(text) - len(text.lstrip())
    return TextLine(trimmed, glyphs[left:left + len(trimmed)])


def text_lines(page):
    height = page.get_height()
    with closing(page.get_textpage()) as textpage:
        count = textpage.count_chars()
        if count > MAX_PAGE_CHARS:
            raise InvalidSource("pdf-text-limit")
        chars, glyphs, lines = [], [], []
        for index in range(count):
            code = raw.FPDFText_GetUnicode(textpage, index)
            if code in (0, 0xfffe) or code > 0x10ffff:
                continue
            ch = chr(code)
            if ch in "\r\n":
                if chars and any(glyphs):
                    lines.append(char_line(chars, glyphs))
                chars, glyphs = [], []
                continue
            chars.append(ch)
            if ch.isspace():
                glyphs.append(None)
                continue
            left, bottom, right, top = textpage.get_charbox(index)
            glyphs.append(Rect(left, height - top, right, height - bottom))
        if chars and any(glyphs):
            lines.append(char_line(chars, glyphs))
    return lines


def identify_sheets(document, metadata):
    if not 1 <= len(document) <= MAX_FLOORS + 8:
        raise UnsupportedSource("unsupported-pdf-page-count")
    wanted = {normalized_floor_name(floor["name"]): floor for floor in metadata}
    sheets = {}
    address_heading = None
    building_summary_count = 0
    grade_totals = {"above": [], "below": []}
    for index in range(len(document)):
        with closing(document.get_page(index)) as page:
            if page.get_rotation() != 0 or page.get_bbox() != (0, 0, *page.get_size()):
                raise UnsupportedSource("unsupported-pdf-page-transform")
            lines = text_lines(page)
        if not lines:
            continue
        for line in lines:
            match = GRADE_TOTAL.fullmatch(line.text)
            if match:
                amount = 0 if match[2].upper() == "N/A" else float(match[2].split()[0].replace(",", ""))
                grade_totals[match[1].lower()].append(amount)
        summary = next((match for line in lines[:4] if (match := SUMMARY_HEADING.fullmatch(line.text))), None)
        if summary:
            building_summary_count += 1
            grade_totals["above"].append(float(summary[1].replace(",", "")))
            continue
        for line in lines[1:4]:
            match = FLOOR_HEADING.fullmatch(line.text)
            if match:
                break
        else:
            continue
        if not any(FOOTER.lower() in line.text.lower() for line in lines[-8:]):
            raise UnsupportedSource("unrecognized-iguide-pdf")
        heading = normalized_floor_name(lines[0].text)
        if address_heading is None:
            address_heading = heading
        elif address_heading != heading:
            raise UnsupportedSource("ambiguous-building")
        name, area = match[1], float(match[2].replace(",", ""))
        key = normalized_floor_name(name)
        if key in sheets or (metadata and key not in wanted):
            raise UnsupportedSource("ambiguous-pdf-floor")
        floor = wanted.get(key, {
            "id": str(len(sheets) + 1), "name": re.sub(r"\s*\(Below Grade\)\s*$", "", name, flags=re.I),
            "isBelowGrade": bool(re.search(r"\b(?:basement|cellar|below grade)\b", name, re.I)),
        })
        provider_area = floor.get("finishedArea")
        if (type(provider_area) in (int, float) and provider_area >= 0
                and abs(provider_area / SQUARE_MM_PER_SQUARE_FOOT - area) > max(1, area * 0.01)):
            raise UnsupportedSource("inconsistent-pdf-floor-area")
        sheets[key] = (index, floor, area, lines)
    if not sheets or building_summary_count > 1 or (metadata and set(sheets) != set(wanted)):
        raise UnsupportedSource("incomplete-pdf-floors")
    for grade, totals in grade_totals.items():
        below_grade = grade == "below"
        calculated = sum(area for _, floor, area, _ in sheets.values() if bool(floor.get("isBelowGrade")) == below_grade)
        if any(abs(total - calculated) > .1 for total in totals):
            raise UnsupportedSource("incomplete-pdf-grade-totals")
    if metadata:
        return [sheets[name] for name in wanted]
    return list(sheets.values())


def feet_scale(lines, width, height):
    for line in lines:
        matches = list(re.finditer(r"\S+", line.text))
        for index, match in enumerate(matches):
            if match[0] != "0":
                continue
            zero = line.bounds(*match.span())
            if zero.y0 <= height * .84 or zero.x0 >= width * .22:
                continue
            rates = []
            for right in matches[index + 1:]:
                if not right[0].isascii() or not right[0].isdigit():
                    break
                value = int(right[0])
                if not value:
                    break
                bounds = line.bounds(*right.span())
                distance = bounds.center[0] - zero.center[0]
                if abs(bounds.center[1] - zero.center[1]) < 1.7 and 0 < distance < width * .33:
                    rates.append(distance / value)
            if len(rates) >= 2 and min(rates) > 2 and max(rates) / min(rates) < 1.08:
                return .3048 / median(rates)
    raise UnsupportedSource("uncalibrated-pdf")


def read_color(getter, obj):
    values = [ctypes.c_uint() for _ in range(4)]
    if not getter(obj, *(ctypes.byref(value) for value in values)) or values[3].value != 255:
        return None
    return tuple(value.value for value in values[:3])


def path_points(obj, count, height):
    matrix = obj.get_matrix()
    paths, points, handles = [], [], []
    curved = False

    def finish(closed=False):
        nonlocal points, curved
        if len(points) >= 2:
            closed = closed or math.dist(points[0], points[-1]) < .015
            if closed and points[0] != points[-1]:
                points.append(points[0])
            paths.append(Subpath(points, closed, curved))
        points, curved = [], False

    for i in range(count):
        segment = raw.FPDFPath_GetPathSegment(obj, i)
        x, y = ctypes.c_float(), ctypes.c_float()
        if not segment or not raw.FPDFPathSegment_GetPoint(segment, ctypes.byref(x), ctypes.byref(y)):
            raise InvalidSource("unreadable-vector-path")
        mapped = matrix.on_point(x.value, y.value)
        point = (mapped[0], height - mapped[1])
        if not all(math.isfinite(value) and abs(value) < 100_000 for value in point):
            raise InvalidSource("invalid-pdf-point")
        kind = raw.FPDFPathSegment_GetType(segment)
        if kind == raw.FPDF_SEGMENT_MOVETO and not handles:
            finish()
            points.append(point)
        elif kind == raw.FPDF_SEGMENT_LINETO and points and not handles:
            if math.dist(points[-1], point) >= .015:
                points.append(point)
        elif kind == raw.FPDF_SEGMENT_BEZIERTO and points:
            handles.append(point)
            if len(handles) == 3:
                a = points[-1]
                b, c, d = handles
                for step in range(1, 7):
                    t = step / 6
                    u = 1 - t
                    points.append(tuple(u**3*a[j] + 3*u*u*t*b[j] + 3*u*t*t*c[j] + t**3*d[j] for j in (0, 1)))
                handles = []
                curved = True
        else:
            raise InvalidSource("invalid-pdf-path-command")
        if raw.FPDFPathSegment_GetClose(segment):
            if handles:
                raise InvalidSource("incomplete-pdf-path")
            finish(True)
    if handles:
        raise InvalidSource("incomplete-pdf-path")
    finish()
    return paths


def extract_drawings(page):
    height = page.get_height()
    drawings = []
    budget = MAX_PATH_SEGMENTS
    for obj in page.get_objects(filter=[raw.FPDF_PAGEOBJ_PATH], max_depth=1):
        nseg = raw.FPDFPath_CountSegments(obj)
        budget -= nseg
        if nseg < 0 or budget < 0 or len(drawings) > 5_000:
            raise InvalidSource("pdf-vector-limit")
        if nseg == 0:
            continue
        filled, stroked = ctypes.c_int(), ctypes.c_int()
        if not raw.FPDFPath_GetDrawMode(obj, ctypes.byref(filled), ctypes.byref(stroked)):
            continue
        if not filled.value and not stroked.value:
            continue
        a, b, c, d = obj.get_bounds()
        rect = Rect(a, height - d, c, height - b)
        paths = path_points(obj, nseg, height)
        fill = read_color(raw.FPDFPageObj_GetFillColor, obj) if filled.value else None
        stroke = read_color(raw.FPDFPageObj_GetStrokeColor, obj) if stroked.value else None
        drawings.append(Drawing(rect, fill, stroke, paths, nseg))
    return drawings


def rings(drawing):
    for path in drawing.paths:
        if not path.closed or path.curved:
            continue
        ring = path.points[:-1]
        if len(ring) >= 3 and abs(polygon_area(ring)) > .4:
            yield ring


def wall_height(floor):
    samples = []
    for room in floor.get("rooms", []):
        for wall in room.get("wallSegments", []):
            height = wall.get("height")
            length = wall.get("length", 1000)
            if type(height) in (int, float) and type(length) in (int, float) and 1900 <= height <= 3800 and 0 < length < 1_000_000:
                samples.append((height, length))
    if not samples:
        return 2.5, "Default display height"
    remaining = sum(length for _, length in samples) / 2
    for height, length in sorted(samples):
        remaining -= length
        if remaining <= 0:
            return round(height / 1000, 3), "Representative height from measured wall segments"
    raise InvalidSource("invalid-wall-height-samples")


def floor_labels(lines, wall):
    labels = []
    stairs = []
    for index, line in enumerate(lines):
        bounds = line.bounds()
        point = bounds.center
        if not wall.contains_point(point):
            continue
        if line.text.upper() in {"UP", "DN", "DOWN"}:
            stairs.append(point)
        if not ROOM_TOKENS.fullmatch(line.text):
            continue
        label = {"name": line.text.title(), "point": point}
        if index + 1 < len(lines):
            dimensions = lines[index + 1]
            match = DIMENSIONS.fullmatch(dimensions.text)
            if match:
                box = dimensions.bounds()
                if 0 < box.center[1] - bounds.center[1] <= 24 and abs(box.center[0] - point[0]) <= 18:
                    label["dimensions"] = match[0]
        labels.append(label)
    return labels, stairs


def recover_details(drawings, wall, stairs, scale, transform):
    picked, seen = [], set()
    for drawing in drawings:
        if drawing is wall or not wall.rect.contains(drawing.rect):
            continue
        width = drawing.rect.width * scale
        height = drawing.rect.height * scale
        extent = max(width, height)
        if extent < .27 or extent > 5 or width + height > 8:
            continue
        near_stair = any(math.dist(drawing.rect.center, anchor) * scale < 1.25 for anchor in stairs)
        dark = drawing.stroke is not None and max(drawing.stroke) < 115
        stair_line = near_stair and dark and .32 <= extent <= 2.1 and min(width, height) < .09
        fixture = (drawing.fill == BLACK or dark) and drawing.source_segments >= 3 and min(width, height) >= .18
        if not stair_line and not fixture:
            continue
        for path in drawing.paths:
            if sum(math.dist(a, b) for a, b in zip(path.points, path.points[1:])) * scale < .22:
                continue
            points = [transform(point) for point in (path.points[:-1] if path.closed else path.points)]
            if len(points) >= (3 if path.closed else 2):
                signature = tuple(tuple(round(value, 2) for value in point) for point in points)
                if signature not in seen and signature[::-1] not in seen:
                    seen.add(signature)
                    picked.append({"closed": path.closed, "kind": "stair" if near_stair else "fixture", "points": points})
    return picked


def opening_axis(ring):
    a, b, c, d = ring

    def middle(p, q):
        return ((p[0] + q[0]) / 2, (p[1] + q[1]) / 2)

    first, last = (middle(a, d), middle(b, c)) if math.dist(a, b) >= math.dist(b, c) else (middle(a, b), middle(c, d))
    width = math.dist(first, last)
    return first, last, width, abs(polygon_area(ring)) / max(width, .0001)


def wall_distance(point, edge):
    x, y = point
    a, b = edge
    vx, vy = b[0] - a[0], b[1] - a[1]
    length_sq = vx * vx + vy * vy
    if not length_sq:
        return math.dist(point, a)
    ratio = max(0.0, min(1.0, ((x - a[0]) * vx + (y - a[1]) * vy) / length_sq))
    return math.hypot(x - a[0] - ratio * vx, y - a[1] - ratio * vy)


def model_floor(page, metadata, area, lines):
    drawings = extract_drawings(page)
    candidates = [d for d in drawings if d.fill == BLACK and d.source_segments > 30]
    if not candidates:
        raise UnsupportedSource("missing-pdf-wall-vectors")
    scale = feet_scale(lines, *page.get_size())
    wall = max(candidates, key=lambda d: d.rect.width * d.rect.height)
    cx, cy = wall.rect.center

    def transform(point):
        return [round((point[0] - cx) * scale, 4), round((point[1] - cy) * scale, 4)]

    outlines = [[transform(p) for p in ring] for ring in rings(wall)]
    walls = [(a, b) for ring in outlines for a, b in zip(ring, ring[1:] + ring[:1]) if math.dist(a, b) > .013]
    if len(walls) < 8:
        raise UnsupportedSource("insufficient-pdf-wall-vectors")
    # Organize filled wall shapes while contours are still in source PDF points.
    # The nesting helper's minimum polygon area is expressed in its input units.
    solids = [{"outer": [transform(p) for p in solid["outer"]],
               "holes": [[transform(p) for p in ring] for ring in solid["holes"]]}
              for solid in group_solids(list(rings(wall)))]

    labels, stairs = floor_labels(lines, wall.rect)
    openings, room_polygons = [], []
    discarded = 0
    tolerance = .35
    thickness = metadata.get("wallThickness")
    if type(thickness) in (int, float) and 0 < thickness < 1000:
        tolerance = max(tolerance, thickness * .0012)
    for drawing in drawings:
        if drawing.fill is None or not wall.rect.contains(drawing.rect):
            continue
        if drawing.fill in (WINDOW, DOOR):
            for ring in rings(drawing):
                if len(ring) != 4:
                    continue
                a, b, width, depth = opening_axis(ring)
                if not (.42 <= width * scale <= 5.5 and .06 <= depth * scale <= .5 and width / depth > 2):
                    continue
                a, b = transform(a), transform(b)
                if all(any(wall_distance(jamb, edge) <= tolerance for edge in walls) for jamb in (a, b)):
                    openings.append({"kind": "window" if drawing.fill == WINDOW else "door",
                                     "a": a, "b": b, "footprint": [transform(p) for p in ring]})
                else:
                    discarded += 1
        elif drawing.fill not in (BLACK, (255, 255, 255)) and min(drawing.fill) >= 145:
            room_polygons.extend(ring for ring in rings(drawing) if 1.5 < abs(polygon_area(ring)) * scale**2 < 160)
    room_polygons.sort(key=lambda poly: abs(polygon_area(poly)))
    rooms = []
    for label in labels:
        point = label["point"]
        found = next((poly for poly in room_polygons if point_in_polygon(point, poly)), None)
        if found and not any(point_in_polygon(other["point"], found) for other in labels if other is not label):
            rooms.append({"name": label["name"], "polygon": [transform(p) for p in found]})
    for label in labels:
        label["point"] = transform(label["point"])
    height, height_source = wall_height(metadata)
    floor = {
        "id": metadata["id"], "name": title_floor(metadata["name"]),
        "areaSqft": area, "areaSource": "iGUIDE floor sheet",
        "belowGrade": bool(metadata.get("isBelowGrade")),
        "heightMeters": height, "heightEstimated": True, "heightSource": height_source,
        "wallSolids": solids, "walls": [{"a": a, "b": b} for a, b in walls],
        "rooms": rooms, "openings": openings, "labels": labels,
        "details": recover_details(drawings, wall, stairs, scale, transform),
    }
    return floor, discarded


def convert_pdf(path, metadata):
    try:
        with pdfium.PdfDocument(path) as pdf:
            floors, warnings = [], []
            for index, facts, area, lines in identify_sheets(pdf, metadata):
                with closing(pdf.get_page(index)) as page:
                    floor, discarded = model_floor(page, facts, area, lines)
                floors.append(floor)
                if discarded:
                    warnings.append(f"{floor['name']}: {discarded} openings without usable wall geometry were omitted.")
            return format_model("iguide-vector-pdf", "iGUIDE vector floor plan",
                                {"unit": "meters", "method": "Printed PDF scale bar"}, floors, warnings)
    except pdfium.PdfiumError as error:
        raise UnsupportedSource("unreadable-pdf") from error
