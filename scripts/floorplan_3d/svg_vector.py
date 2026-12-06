"""Extract neutral geometry from recognized iGUIDE SVG floor layers."""

from __future__ import annotations

import math
import re
import statistics
import zipfile
from pathlib import PurePosixPath
from xml.etree import ElementTree

from geometry import (
    MAX_FLOORS, MAX_INPUT_BYTES, SQUARE_MM_PER_SQUARE_FOOT,
    InvalidSource, UnsupportedSource, format_model, title_floor,
)

SQFT_PER_SQM = 1 / 0.09290304
NUMBER = r"[+-]?(?:\d+\.\d*|\.\d+|\d+)(?:[Ee][+-]?\d+)?"
TOKEN = re.compile(rf"{NUMBER}|[A-Za-z]")
FLOOR_FILE = re.compile(r"(?:^|/)floor_(imperial|metric)_[a-z]+_(\d+)\.svg$", re.I)
AREA_LABEL = re.compile(r"([\d,.]+)\s*(sq\s*ft|ft²|sq\s*m|m²|m2)\b", re.I)
IDENTITY = (1, 0, 0, 1, 0, 0)


class UnsupportedFloor(UnsupportedSource):
    """An SVG cannot provide a trustworthy floor model."""

def local_name(element):
    return element.tag.rsplit("}", 1)[-1]


def numbers(text):
    values = [float(m) for m in re.findall(NUMBER, text or "")]
    if len(values) > 25_000 or any(not math.isfinite(value) or abs(value) > 10_000_000 for value in values):
        raise InvalidSource("invalid-svg-coordinates")
    return values


def mul(parent, local):
    a, b, c, d, e, f = parent
    g, h, i, j, k, l = local
    return (a*g+c*h, b*g+d*h, a*i+c*j, b*i+d*j, a*k+c*l+e, b*k+d*l+f)


def transform(point, matrix):
    x, y = point
    a, b, c, d, e, f = matrix
    return a*x+c*y+e, b*x+d*y+f


def svg_transform(value):
    matrix = IDENTITY
    if not value:
        return matrix
    matches = list(re.finditer(r"(\w+)\(([^)]*)\)", value))
    if re.sub(r"(\w+)\(([^)]*)\)|[\s,]+", "", value):
        raise UnsupportedFloor("Unsupported SVG transform")
    for match in matches:
        cmd, values = match[1], numbers(match[2])
        if cmd == "matrix" and len(values) == 6:
            local = tuple(values)
        elif cmd == "translate" and len(values) in (1, 2):
            local = (1, 0, 0, 1, values[0], values[1] if len(values) == 2 else 0)
        elif cmd == "scale" and len(values) in (1, 2):
            local = (values[0], 0, 0, values[-1], 0, 0)
        elif cmd == "rotate" and len(values) in (1, 3):
            angle = math.radians(values[0])
            cosine, sine = math.cos(angle), math.sin(angle)
            local = (cosine, sine, -sine, cosine, 0, 0)
            if len(values) == 3:
                x, y = values[1:]
                local = (cosine, sine, -sine, cosine, x-cosine*x+sine*y, y-sine*x-cosine*y)
        else:
            raise UnsupportedFloor(f"Unsupported SVG transform {cmd}")
        matrix = mul(matrix, local)
    return matrix


def walk(element, parent=IDENTITY):
    matrix = mul(parent, svg_transform(element.get("transform")))
    yield element, matrix
    for child in element:
        yield from walk(child, matrix)


def descendants(element, matrix):
    for child in element:
        yield from walk(child, matrix)


def closed_points(points):
    out = []
    for point in points:
        if not out or math.dist(out[-1], point) > 0.00001:
            out.append(point)
    if len(out) > 1 and math.dist(out[0], out[-1]) <= 0.00001:
        out.pop()
    return out


def polygon_area(points):
    if len(points) < 3:
        return 0.0
    return 0.5 * sum(a[0]*b[1]-b[0]*a[1] for a, b in edges(points))


def edges(points):
    return zip(points, points[1:] + points[:1])


def point_in_polygon(point, polygon):
    x, y = point
    return bool(sum((a[1] > y) != (b[1] > y) and x < (b[0]-a[0])*(y-a[1])/(b[1]-a[1])+a[0]
                    for a, b in edges(polygon)) % 2)


def arc_points(start, end, rx, ry, rotation, large_arc, sweep):
    """Sample the authored SVG elliptical segment using endpoint parameterization."""
    rx, ry = abs(rx), abs(ry)
    if start == end:
        return []
    if not rx or not ry:
        return [end]
    angle = math.radians(rotation)
    cos_a, sin_a = math.cos(angle), math.sin(angle)
    dx, dy = (start[0]-end[0])/2, (start[1]-end[1])/2
    local_x = cos_a*dx + sin_a*dy
    local_y = -sin_a*dx + cos_a*dy
    correction = (local_x/rx)**2 + (local_y/ry)**2
    if correction > 1:
        rx *= math.sqrt(correction)
        ry *= math.sqrt(correction)
    denom = (rx*local_y)**2 + (ry*local_x)**2
    numerator = max(0.0, (rx*ry)**2 - denom)
    sign = -1 if large_arc == sweep else 1
    multiplier = sign*math.sqrt(numerator/denom) if denom else 0.0
    center_x = multiplier*rx*local_y/ry
    center_y = -multiplier*ry*local_x/rx
    ux, uy = (local_x-center_x)/rx, (local_y-center_y)/ry
    vx, vy = (-local_x-center_x)/rx, (-local_y-center_y)/ry
    start_angle = math.atan2(uy,ux)
    span = math.atan2(ux*vy-uy*vx, ux*vx+uy*vy)
    if sweep and span < 0:
        span += math.tau
    elif not sweep and span > 0:
        span -= math.tau
    center_world_x = (start[0]+end[0])/2 + cos_a*center_x - sin_a*center_y
    center_world_y = (start[1]+end[1])/2 + sin_a*center_x + cos_a*center_y
    steps = max(2, math.ceil(abs(span) / (math.pi/12)))
    points = []
    for i in range(1, steps):
        t = start_angle + span * i / steps
        x, y = rx*math.cos(t), ry*math.sin(t)
        points.append((center_world_x+cos_a*x-sin_a*y, center_world_y+sin_a*x+cos_a*y))
    return [*points,end]


def svg_subpaths(path):
    """Parse provider plan path commands and flatten authored quadratic/cubic curves."""
    arity = dict(M=2, L=2, H=1, V=1, C=6, S=4, Q=4, T=2, A=7)
    tokens = TOKEN.findall(path)
    if len(tokens) > 25_000:
        raise InvalidSource("svg-path-limit")
    if re.sub(r"[\s,]+", "", TOKEN.sub("", path)):
        raise UnsupportedFloor("Invalid SVG path syntax")
    paths, ring = [], []
    previous = (0.0, 0.0)
    start = previous
    command = last_command = ""
    control = None
    i = 0
    while i < len(tokens):
        if tokens[i].isalpha():
            command = tokens[i]
            i += 1
        op = command.upper()
        if op == "Z":
            if len(ring) >= 2:
                paths.append((closed_points(ring), True))
            ring = []
            previous = start
            last_command = op
            control = None
            command = ""
            continue
        if op not in arity:
            raise UnsupportedFloor(f"Unsupported plan path command {op or '(empty)'}")
        count = arity[op]
        try:
            args = [float(x) for x in tokens[i:i+count]]
        except ValueError as error:
            raise UnsupportedFloor("Missing path coordinates") from error
        if len(args) != count:
            raise UnsupportedFloor("Incomplete SVG path")
        i += count
        px, py = previous
        relative = command.islower()
        point = lambda x, y: (x+px, y+py) if relative else (x, y)
        last = point(*args[-2:]) if count > 1 else previous
        if op == "M":
            if len(ring) >= 2:
                paths.append((closed_points(ring),math.dist(ring[0],ring[-1]) <= 0.00001))
            ring = [last]
            start = last
            command = "l" if relative else "L"
        elif op == "L":
            ring.append(last)
        elif op in ("H", "V"):
            last = (args[0]+px if relative else args[0], py) if op == "H" else (px, args[0]+py if relative else args[0])
            ring.append(last)
        elif op == "A":
            if any(flag not in (0,1) for flag in args[3:5]):
                raise UnsupportedFloor("Invalid SVG arc flag")
            ring.extend(arc_points(previous,last,*args[:5]))
        else:
            if op == "C":
                handles = [point(*args[:2]), point(*args[2:4])]
            elif op == "S":
                reflected = (2*px-control[0], 2*py-control[1]) if last_command in ("C", "S") and control is not None else previous
                handles = [reflected, point(*args[:2])]
            elif op == "Q":
                handles = [point(*args[:2])]
            else:
                reflected = (2*px-control[0], 2*py-control[1]) if last_command in ("Q", "T") and control is not None else previous
                handles = [reflected]
            vertices = [previous, *handles, last]
            for step in range(1, 13):
                t = step / 12
                curve = vertices
                while len(curve) > 1:
                    curve = [((1-t)*a[0]+t*b[0], (1-t)*a[1]+t*b[1]) for a,b in zip(curve,curve[1:])]
                ring.append(curve[0])
            control = handles[-1]
        last_command = op
        previous = last
    if len(ring) >= 2:
        paths.append((closed_points(ring), math.dist(ring[0],ring[-1]) <= 0.00001))
    return paths


def path_rings(path):
    return [points for points, _ in svg_subpaths(path) if len(points) >= 3]


def shape_rings(element):
    if local_name(element) == "path":
        return path_rings(element.get("d", ""))
    if local_name(element) == "polygon":
        coords = numbers(element.get("points"))
        return [closed_points(list(zip(coords[::2], coords[1::2], strict=True)))]
    return []


def group_solids(rings):
    """Separate disjoint filled SVG pieces and nested hole contours."""
    ordered = sorted((r for r in rings if abs(polygon_area(r)) > 0.1), key=lambda r: -abs(polygon_area(r)))
    parents, shells, results = [], {}, []
    for index, ring in enumerate(ordered):
        parent = next((idx for idx in range(index-1,-1,-1) if all(point_in_polygon(p,ordered[idx]) for p in ring)), None)
        depth = (parents[parent][1] + 1) if parent is not None else 0
        parents.append((parent, depth))
        if depth % 2:
            if parent in shells:
                shells[parent]["holes"].append(ring)
        else:
            shells[index] = {"outer": ring, "holes": []}
            results.append(shells[index])
    return results


def safe_text(value, fallback=""):
    if not isinstance(value, str):
        return fallback
    value = " ".join(value.split())[:128]
    if not value or re.search(r"[<>]|://|authtoken|token=|[A-F0-9]{48,}", value, re.I):
        return fallback
    return value


def provider_id(value):
    match = re.fullmatch(r"(?:floor|room|door|window)?(\d+)", str(value or ""), re.I)
    return int(match[1]) if match else None


def parse_label(element, matrix):
    lines = []
    for child, child_matrix in walk(element, matrix):
        if local_name(child) != "text":
            continue
        label = safe_text("".join(child.itertext()))
        if label:
            pos = transform((float(child.get("x",0)),float(child.get("y",0))),child_matrix)
            lines.append((pos,label))
    if not lines:
        return None
    area = None
    for _,text in lines[1:]:
        match = AREA_LABEL.search(text)
        if match:
            area = float(match[1].replace(",",""))
            if "m" in match[2].lower():
                area *= SQFT_PER_SQM
            break
    pos, label = lines[0]
    dimension = next((text for _, text in lines[1:] if re.search(r"\d.+\s[x×]\s\d",text,re.I)
                      and not AREA_LABEL.search(text)),None)
    return {"point":pos, "label":label, "dimensions":dimension, "areaSqft":area,
            "weight":2 if area is not None else 1 if dimension else 0}


def primitive_outlines(element):
    """Outline only drawing primitives present in the provider symbol or layer."""
    tag = local_name(element)
    if tag == "path":
        return svg_subpaths(element.get("d", ""))
    if tag in ("polygon", "polyline"):
        coords = numbers(element.get("points"))
        points = closed_points(list(zip(coords[::2],coords[1::2],strict=True)))
        return [(points, tag=="polygon")]
    if tag == "line":
        start = float(element.get("x1",0)),float(element.get("y1",0))
        end = float(element.get("x2",0)),float(element.get("y2",0))
        return [([start,end],False)]
    if tag in ("circle", "ellipse"):
        cx,cy = (float(element.get(axis,0)) for axis in ("cx","cy"))
        rx = float(element.get("r" if tag=="circle" else "rx",0))
        ry = float(element.get("r" if tag=="circle" else "ry",0))
        if rx>0 and ry>0:
            points = [(cx+rx*math.cos(i*math.tau/32),cy+ry*math.sin(i*math.tau/32)) for i in range(32)]
            return [(points,True)]
    if tag == "rect":
        x,y,w,h = (float(element.get(key,0)) for key in ("x","y","width","height"))
        if w<=0 or h<=0:
            return []
        rx = min(float(element.get("rx") or element.get("ry") or 0), w/2)
        ry = min(float(element.get("ry") or element.get("rx") or 0), h/2)
        if rx<=0 or ry<=0:
            return [([(x,y),(x+w,y),(x+w,y+h),(x,y+h)],True)]
        rounded = []
        for j, (cx,cy) in enumerate(((x+w-rx,y+ry),(x+w-rx,y+h-ry),(x+rx,y+h-ry),(x+rx,y+ry))):
            for i in range(7):
                angle = ((j-1) + i/6) * math.pi/2
                rounded.append((cx+rx*math.cos(angle),cy+ry*math.sin(angle)))
        return [(rounded,True)]
    return []


def symbol_viewport(use, symbol, matrix):
    view = numbers(symbol.get("viewBox"))
    if len(view)!=4 or min(view[2:])<=0:
        raise UnsupportedFloor("Provider detail symbol has no usable viewport")
    x,y,w,h = (float(use.get(key,0)) for key in ("x","y","width","height"))
    if w<=0 or h<=0:
        raise UnsupportedFloor("Provider detail instance has no positive dimensions")
    vx,vy,vw,vh = view
    sx,sy = w/vw,h/vh
    align,*mode = (symbol.get("preserveAspectRatio") or "xMidYMid meet").split()
    if align!="none":
        size = max(sx,sy) if mode==["slice"] else min(sx,sy)
        x += (w-vw*size)*(1 if "xMax" in align else 0.5 if "xMid" in align else 0)
        y += (h-vh*size)*(1 if "YMax" in align else 0.5 if "YMid" in align else 0)
        sx=sy=size
    return mul(matrix,(sx,0,0,sy,x-vx*sx,y-vy*sy))


def detail_outlines(element, matrix, kind):
    return [{"points":[transform(p,matrix) for p in outline],"kind":kind,"closed":closed}
            for outline,closed in primitive_outlines(element) if len(outline)>=(3 if closed else 2)]


def source_details(root, layers, warnings):
    """Expand local SVG symbol references without executing or fetching content."""
    records = []
    instance_counts = {"fixture":0,"furniture":0,"stair":0}
    source_counts = instance_counts.copy()
    symbols = {node.get("id"):node for node in root.iter() if local_name(node)=="symbol" and node.get("id")}
    for group_id, kind in (("objectlines","object-line"),("cosmeticlines","cosmetic-line")):
        if group_id in layers:
            group, matrix = layers[group_id]
            for node, local_matrix in descendants(group,matrix):
                records.extend(detail_outlines(node,local_matrix,kind))
    for group_id in ("nonstructural-objects","structural-objects"):
        if group_id not in layers:
            continue
        group,matrix = layers[group_id]
        for obj in group:
            classes = set((obj.get("class") or "").split())
            if local_name(obj)!="g" or {"door","window"} & classes:
                continue
            for use,use_matrix in walk(obj,matrix):
                if local_name(use)!="use":
                    continue
                href = use.get("{http://www.w3.org/1999/xlink}href") or use.get("href") or ""
                classes = (use.get("class") or "").lower()
                if "stair" in href.lower():
                    kind = "stair"
                elif "freestanding" in classes:
                    kind = "furniture"
                elif "fixture" in classes:
                    kind = "fixture"
                else:
                    continue
                source_counts[kind]+=1
                symbol = symbols.get(href[1:]) if href.startswith("#") else None
                if symbol is None:
                    warnings.append(f"A source {kind} instance did not reference an available local SVG symbol.")
                    continue
                before = len(records)
                try:
                    projection = symbol_viewport(use,symbol,use_matrix)
                    for node,node_matrix in descendants(symbol,projection):
                        records.extend(detail_outlines(node,node_matrix,kind))
                except (UnsupportedFloor,ValueError):
                    del records[before:]
                if len(records)>before:
                    instance_counts[kind]+=1
                else:
                    warnings.append(f"A source {kind} symbol had no supported outline.")
    return records,instance_counts,source_counts


def read_svg(root, floor_id, floor_meta):
    top = {a.get("id"): (a, matrix) for a,matrix in walk(root) if a.get("id")}
    if not all(key in top for key in ("rooms","walls","structural-objects")):
        raise UnsupportedFloor("Missing provider room, wall, or structural-opening layers")
    room_groups, room_matrix = top["rooms"]
    meta_rooms = {provider_id(room.get("id")):room for room in floor_meta.get("rooms",[])}
    labels = []
    if "labels" in top:
        label_group, label_matrix = top["labels"]
        labels = [label for node in label_group if (label := parse_label(node,label_matrix))]
    floor_name = safe_text(floor_meta.get("name"),f"Floor {floor_id}")
    if floor_name == floor_name.upper():
        floor_name = title_floor(floor_name)
    warnings = []
    rooms, anchors = [], []
    room_source, excluded = 0, 0
    for node,matrix in descendants(room_groups, room_matrix):
        classes = (node.get("class") or "").lower().split()
        if local_name(node) != "g" or "room" not in classes:
            continue
        room_source += 1
        category = next((x for x in classes if x!="room"),"")
        if category in {"void-space","void","open-to-below","window-well","open-to-above"}:
            excluded += 1
            continue
        room_id = provider_id(node.get("id"))
        meta = meta_rooms.get(room_id,{})
        outlines=[]
        for child in node:
            for ring in shape_rings(child):
                child_matrix = mul(matrix,svg_transform(child.get("transform")))
                outlines.append([transform(p,child_matrix) for p in ring])
        if not outlines:
            warnings.append(f"{floor_name}: room {room_id or '?'} has no provider polygon.")
            continue
        polygon = max(outlines,key=lambda s:abs(polygon_area(s)))
        raw_area = abs(polygon_area(polygon))
        if raw_area <= 0.1:
            warnings.append(f"{floor_name}: room {room_id or '?'} has degenerate geometry.")
            continue
        inside = sorted((label for label in labels if point_in_polygon(label["point"],polygon)),key=lambda label:-label["weight"])
        label = inside[0] if inside else {}
        name = safe_text(meta.get("name") or label.get("label") or meta.get("type"),"")
        if not name:
            name = category.replace("-"," ").title() if category not in {"","other","unspecified"} else f"Room {len(rooms)+1}"
        if name.isupper() and len(name) > 3:
            name = name.title()
        official_sqmm = meta.get("area")
        if isinstance(official_sqmm,(int,float)) and official_sqmm > 0:
            anchors.append(("iGUIDE measurement summary",math.sqrt(official_sqmm/raw_area)/1000))
        elif label.get("areaSqft",0) and label["areaSqft"] >= 25:
            anchors.append(("dimensioned SVG room labels",math.sqrt(label["areaSqft"]/SQFT_PER_SQM/raw_area)))
        room = {"id": room_id, "name": name, "polygon": polygon}
        if safe_text(category):
            room["category"] = category
        rooms.append(room)
    walls_group, wall_matrix = top["walls"]
    wall_rings=[]
    for node,matrix in descendants(walls_group, wall_matrix):
        # The group matrix includes ancestors and the node itself.
        for ring in shape_rings(node):
            wall_rings.append([transform(p,matrix) for p in ring])
    wall_solids = group_solids(wall_rings)
    opening_group, opening_matrix = top["structural-objects"]
    openings=[]
    source_openings = {"door":0,"window":0}
    for node,matrix in descendants(opening_group, opening_matrix):
        classes = (node.get("class") or "").lower().split()
        kind=next((c for c in ("door","window") if c in classes),None)
        if not kind or local_name(node) != "g":
            continue
        source_openings[kind] += 1
        opening_rect=next((e for e in node if local_name(e)=="rect" and f"{kind}-rect" in (e.get("class") or "").split()),None)
        if opening_rect is None:
            continue
        x,y,w,h=(float(opening_rect.get(key,0)) for key in ("x","y","width","height"))
        if w<=0 or h<=0:
            continue
        local_matrix=mul(matrix,svg_transform(opening_rect.get("transform")))
        footprint=[transform(p,local_matrix) for p in ((x,y),(x+w,y),(x+w,y+h),(x,y+h))]
        a,b=(transform(p,local_matrix) for p in ((x,y+h/2),(x+w,y+h/2)))
        if math.dist(a,b)<=0:
            continue
        openings.append({"kind":kind,"id":provider_id(node.get("id")),"a":a,"b":b,"footprint":footprint})
    represented={kind:sum(o["kind"]==kind for o in openings) for kind in source_openings}
    if represented!=source_openings:
        warnings.append(f"{floor_name}: {sum(source_openings.values())-len(openings)} source openings lack usable footprint geometry.")
    if not rooms or not wall_solids:
        raise UnsupportedFloor(f"{floor_name} does not have usable provider room and wall polygons")
    details, instances, source_instances = source_details(root,top,warnings)
    room_labels = [{"name":label["label"],"point":label["point"],
                    **({"dimensions":label["dimensions"]} if label["dimensions"] else {})}
                    for label in labels if any(point_in_polygon(label["point"],room["polygon"]) for room in rooms)]
    return {"id":floor_id,"name":floor_name,"rooms":rooms,"wallSolids":wall_solids,"openings":openings,
            "details":details,"labels":room_labels,"_anchors":anchors,"_meta":floor_meta,"_warnings":warnings,
            "qa":{"sourceRooms":room_source,"renderedRooms":len(rooms),"omittedVoidRooms":excluded,
                  "wallPieces":len(wall_solids),"sourceOpenings":source_openings,"renderedOpenings":represented,
                  "sourceDetailInstances":source_instances,"detailInstances":instances,"detailPaths":len(details),
                  "roomLabels":len(room_labels),
                  "dimensionLabels":sum("dimensions" in label for label in room_labels)}}


ALLOWED_TAGS = {
    "svg", "g", "polygon", "polyline", "circle", "ellipse", "line", "path", "rect",
    "use", "text", "tspan", "symbol", "defs", "pattern", "mask", "style", "title", "desc", "clipPath",
}


def trusted_tree(data):
    if len(data) > MAX_INPUT_BYTES:
        raise InvalidSource("svg-size-limit")
    try:
        text = data.decode("utf-8-sig")
    except UnicodeError as error:
        raise UnsupportedSource("unsupported-svg-encoding") from error
    if re.search(r"<!DOCTYPE|<!ENTITY", text, re.I):
        raise InvalidSource("unsafe-svg-entity")
    try:
        root = ElementTree.fromstring(text)
    except ElementTree.ParseError as error:
        raise InvalidSource("malformed-svg") from error
    if local_name(root) != "svg":
        raise UnsupportedSource("unrecognized-svg")
    queue = [(root, 0)]
    ids = set()
    seen = 0
    while queue:
        element, depth = queue.pop()
        seen += 1
        if seen > 30_000 or depth > 32:
            raise InvalidSource("svg-complexity-limit")
        if local_name(element) not in ALLOWED_TAGS:
            raise InvalidSource("unsafe-svg-element")
        identifier = element.get("id")
        if identifier:
            if identifier in ids:
                raise InvalidSource("duplicate-svg-id")
            ids.add(identifier)
        for name, value in element.attrib.items():
            attribute = name.rsplit("}", 1)[-1].lower()
            if attribute.startswith("on") or (attribute in ("href", "src") and not re.fullmatch(r"#[\w.:-]+", value)):
                raise InvalidSource("unsafe-svg-reference")
        queue.extend((child, depth + 1) for child in element)
    return root


def svg_entries(paths):
    for path in paths:
        if not zipfile.is_zipfile(path):
            yield path.name, path.read_bytes()
            continue
        with zipfile.ZipFile(path) as archive:
            entries = archive.infolist()
            if len(entries) > 200:
                raise InvalidSource("svg-archive-entry-limit")
            total_size = 0
            for entry in entries:
                name = PurePosixPath(entry.filename)
                if name.is_absolute() or ".." in name.parts or "\\" in entry.filename:
                    raise InvalidSource("unsafe-svg-archive-path")
                if not FLOOR_FILE.search(entry.filename):
                    continue
                total_size += entry.file_size
                if entry.flag_bits & 1 or entry.file_size > MAX_INPUT_BYTES or total_size > 2 * MAX_INPUT_BYTES:
                    raise InvalidSource("svg-archive-size-limit")
                yield name.name, archive.read(entry)


def select_floors(paths, floors):
    if not floors:
        raise UnsupportedSource("missing-svg-floor-metadata")
    expected = {int(floor["id"]) for floor in floors}
    variants = {}
    for name, data in svg_entries(paths):
        root = trusted_tree(data)
        named_floor = FLOOR_FILE.search(name)
        root_id = provider_id(root.get("id"))
        if not root_id or (named_floor and root_id != int(named_floor[2])):
            raise UnsupportedSource("unverified-svg-floor-id")
        key = (root_id, named_floor[1].lower() if named_floor else "native")
        if key in variants:
            raise UnsupportedSource("ambiguous-svg-floor")
        variants[key] = root
    if {floor_id for floor_id, _ in variants} != expected or len(expected) > MAX_FLOORS:
        raise UnsupportedSource("incomplete-svg-floors")
    selected = []
    for metadata in floors:
        floor_id = int(metadata["id"])
        available = [variants[(floor_id, unit)] for unit in ("imperial", "metric", "native") if (floor_id, unit) in variants]
        selected.append(read_svg(available[0], floor_id, metadata))
    return selected


def source_scale(floor):
    anchors = [value for _, value in floor["_anchors"] if math.isfinite(value) and value > 0]
    if len(anchors) < 2:
        return None
    millimeter_matches = sum(abs(value / .001 - 1) <= .045 for value in anchors)
    typical = statistics.median(anchors)
    if millimeter_matches >= max(2, math.ceil(len(anchors) * .60)) and abs(typical / .001 - 1) <= .045:
        return .001
    near = [value for value in anchors if abs(value / typical - 1) <= .035]
    if len(near) >= max(2, math.ceil(len(anchors) * .70)):
        return statistics.median(near)
    return None


def floor_height(meta):
    values=[segment.get("height") for room in meta.get("rooms",[]) for segment in room.get("wallSegments",[])]
    ok=[value for value in values if isinstance(value,(int,float)) and 1600<=value<=6500]
    if ok:
        return round(statistics.median(ok)/1000,3),"Median measured iGUIDE wall height for this floor"
    return 2.65,"Assumed wall height; no measured wall heights were available"



def convert_svg(paths, metadata):
    floors = select_floors(paths, metadata)
    scale = {"unit": "meters", "method": "SVG coordinates calibrated to source room measurements"}
    warnings = []
    for floor in floors:
        factor = source_scale(floor)
        if factor is None:
            raise UnsupportedSource("uncalibrated-svg")
        meta = floor.pop("_meta")
        warnings.extend(floor.pop("_warnings"))
        floor.pop("_anchors")
        floor.pop("qa")
        points = [point for solid in floor["wallSolids"] for point in solid["outer"]]
        min_x, min_y = (min(point[axis] for point in points) for axis in (0, 1))

        def convert(point):
            return [round((point[0] - min_x) * factor, 5), round((point[1] - min_y) * factor, 5)]

        area = meta.get("finishedArea")
        floor["areaSqft"] = round(area / SQUARE_MM_PER_SQUARE_FOOT, 2) if type(area) in (int, float) and math.isfinite(area) and area >= 0 else None
        floor["areaSource"] = "Provider finished area" if floor["areaSqft"] is not None else None
        floor["belowGrade"] = bool(meta.get("isBelowGrade"))
        floor["heightMeters"], floor["heightSource"] = floor_height(meta)
        floor["heightEstimated"] = True
        for room in floor["rooms"]:
            room["polygon"] = [convert(point) for point in room["polygon"]]
        for solid in floor["wallSolids"]:
            solid["outer"] = [convert(point) for point in solid["outer"]]
            solid["holes"] = [[convert(point) for point in ring] for ring in solid["holes"]]
        for opening in floor["openings"]:
            opening["a"] = convert(opening["a"])
            opening["b"] = convert(opening["b"])
            opening["footprint"] = [convert(point) for point in opening["footprint"]]
        for detail in floor["details"]:
            detail["points"] = [convert(point) for point in detail["points"]]
        for label in floor["labels"]:
            label["point"] = convert(label["point"])
        floor["walls"] = [{"a": a, "b": b} for solid in floor["wallSolids"] for ring in [solid["outer"], *solid["holes"]]
                          for a, b in edges(ring) if a != b]
    return format_model("iguide-svg", "iGUIDE vector floor plan", scale, floors, warnings)
