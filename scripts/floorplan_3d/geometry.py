"""Shared geometry contract and limits for offline 3D Plan conversion."""
from __future__ import annotations

import math
import re

MAX_INPUT_BYTES = 12 * 1024 * 1024
MAX_METADATA_BYTES = 2 * 1024 * 1024
MAX_FLOORS = 24
MAX_POINTS = 200_000
MAX_OUTPUT_BYTES = 4 * 1024 * 1024
SQUARE_MM_PER_SQUARE_FOOT = 304.8 ** 2


class UnsupportedSource(ValueError):
    """Supported geometry could not be recovered from a source."""


class InvalidSource(ValueError):
    """Source data violated integrity or resource limits."""


def normalized_floor_name(value):
    return re.sub(r"[^a-z0-9]+", " ", re.sub(r"\(.*?\)", "", value.lower())).strip()


def title_floor(value):
    return re.sub(r"(\d)(St|Nd|Rd|Th)\b", lambda m: m[1] + m[2].lower(), value.title())


def polygon_area(points):
    return 0.5 * sum(a[0] * b[1] - b[0] * a[1] for a, b in zip(points, points[1:] + points[:1]))


def metadata_floors(metadata):
    if metadata is None:
        return []
    if not isinstance(metadata, dict):
        raise InvalidSource("invalid-metadata")
    if "buildings" in metadata:
        buildings = metadata["buildings"]
        if not isinstance(buildings, list) or len(buildings) != 1 or not isinstance(buildings[0], dict):
            raise UnsupportedSource("ambiguous-building")
        metadata = buildings[0]
    if "floors" not in metadata and not metadata:
        return []
    floors = metadata.get("floors")
    if not isinstance(floors, list) or not 1 <= len(floors) <= MAX_FLOORS:
        raise UnsupportedSource("missing-floor-metadata")
    for floor in floors:
        if not isinstance(floor, dict) or not isinstance(floor.get("name"), str):
            raise InvalidSource("invalid-floor-metadata")
        floor_id = floor.get("id")
        if type(floor_id) not in (int, str) or not re.fullmatch(r"[0-9]{1,8}", str(floor_id)):
            raise InvalidSource("invalid-floor-id")
        if not normalized_floor_name(floor["name"]):
            raise InvalidSource("invalid-floor-name")
        rooms = floor.get("rooms", [])
        if not isinstance(rooms, list) or len(rooms) > 500 or not all(isinstance(room, dict) for room in rooms):
            raise InvalidSource("invalid-room-metadata")
        for room in rooms:
            segments = room.get("wallSegments", [])
            if not isinstance(segments, list) or len(segments) > 500 or not all(isinstance(segment, dict) for segment in segments):
                raise InvalidSource("invalid-wall-metadata")
    ids = [int(floor["id"]) for floor in floors]
    names = [normalized_floor_name(floor["name"]) for floor in floors]
    if len(set(ids)) != len(ids) or len(set(names)) != len(names):
        raise UnsupportedSource("ambiguous-floor-metadata")
    return [{**floor, "id": str(int(floor["id"]))} for floor in floors]


def clean_drawing(floor):
    """Guard data at the process boundary before making any artifact usable."""
    solids = floor["wallSolids"]
    if not solids or len(floor["walls"]) < 4:
        raise UnsupportedSource("insufficient-wall-geometry")

    def require_point(point):
        if (len(point) != 2 or any(
            type(value) not in (int, float) or not math.isfinite(value) or abs(value) > 10_000
            for value in point
        )):
            raise InvalidSource("invalid-geometry-point")
        nonlocal points_count
        points_count += 1
        if points_count > MAX_POINTS:
            raise InvalidSource("geometry-limit")

    def require_polygon(points):
        for point in points:
            require_point(point)
        if len(points) < 3 or abs(polygon_area(points)) < 0.00001:
            raise InvalidSource("invalid-geometry-polygon")

    points_count = 0
    for solid in solids:
        require_polygon(solid["outer"])
        for ring in solid["holes"]:
            require_polygon(ring)
    for room in floor["rooms"]:
        require_polygon(room["polygon"])
    for edge in floor["walls"]:
        require_point(edge["a"])
        require_point(edge["b"])
    for opening in floor["openings"]:
        require_point(opening["a"])
        require_point(opening["b"])
        if "footprint" in opening:
            require_polygon(opening["footprint"])
    for label in floor["labels"]:
        require_point(label["point"])
    for detail in floor["details"]:
        for point in detail["points"]:
            require_point(point)
    return floor


def format_model(source_type, source_label, scale, floors, warnings=()):
    if not 1 <= len(floors) <= MAX_FLOORS:
        raise UnsupportedSource("missing-floor")
    for position, floor in enumerate(floors, start=1):
        clean_drawing(floor)
        floor["id"] = str(floor["id"])
        floor["order"] = position
    default_floor = next((floor for floor in floors if not floor["belowGrade"]), floors[0])
    return {
        "schemaVersion": 1,
        "sourceType": source_type,
        "source": source_label,
        "scale": scale,
        "alignmentVerified": False,
        "defaultFloorId": default_floor["id"],
        "warnings": sorted(set(warnings)),
        "floors": floors,
    }
