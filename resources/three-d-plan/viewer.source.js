import {
    BoxGeometry,
    BufferGeometry,
    DoubleSide,
    EdgesGeometry,
    ExtrudeGeometry,
    Float32BufferAttribute,
    Group,
    LineBasicMaterial,
    LineSegments,
    Mesh,
    MeshBasicMaterial,
    PerspectiveCamera,
    Scene,
    Shape,
    ShapeGeometry,
    Vector3,
    WebGLRenderer,
} from 'three';
import { OrbitControls } from 'three/addons/controls/OrbitControls.js';
import polygonClipping from 'polygon-clipping';

const byId = (id) => document.getElementById(id);
const number = new Intl.NumberFormat('en-US', { maximumFractionDigits: 0 });
const valid = (p) => Array.isArray(p) && p.length >= 2 && Number.isFinite(p[0]) && Number.isFinite(p[1]);
const polygon = (p) => Array.isArray(p) && p.length >= 3 && p.every(valid);
const list = (value) => (Array.isArray(value) ? value : []);
const area = (ring) =>
    ring.reduce((sum, p, i) => {
        const q = ring[(i + 1) % ring.length];
        return sum + p[0] * q[1] - q[0] * p[1];
    }, 0) / 2;
const make = (tag, text, style) => {
    const n = document.createElement(tag);
    if (text != null) n.textContent = text;
    if (style) n.className = style;
    return n;
};
function enclosed(p, ring) {
    let inside = false;
    for (let j = ring.length - 1, i = 0; i < ring.length; j = i++) {
        const a = ring[i],
            b = ring[j];
        if (a[1] > p[1] !== b[1] > p[1] && p[0] < ((b[0] - a[0]) * (p[1] - a[1])) / (b[1] - a[1]) + a[0])
            inside = !inside;
    }
    return inside;
}
function ringsToSolids(values) {
    const rings = list(values)
        .filter(polygon)
        .sort((a, b) => Math.abs(area(b)) - Math.abs(area(a)));
    const groups = [],
        seen = [];
    for (const ring of rings) {
        const parent = seen.findLast((item) => enclosed(ring[0], item.ring));
        const depth = parent ? parent.depth + 1 : 0;
        if (depth % 2 === 0) {
            const solid = { outer: ring, holes: [] };
            groups.push(solid);
            seen.push({ ring, depth, solid });
        } else {
            parent.solid.holes.push(ring);
            seen.push({ ring, depth, solid: parent.solid });
        }
    }
    return groups;
}
function centroid(ring) {
    let x = 0,
        y = 0,
        cross = 0;
    for (let i = 0; i < ring.length; i++) {
        const a = ring[i],
            b = ring[(i + 1) % ring.length],
            c = a[0] * b[1] - b[0] * a[1];
        cross += c;
        x += (a[0] + b[0]) * c;
        y += (a[1] + b[1]) * c;
    }
    return Math.abs(cross) > 1e-8 ? [x / (3 * cross), y / (3 * cross)] : ring[0];
}
function initialize(model) {
    const floors = list(model.floors)
        .map((floor) => {
            const walls = list(floor.walls).filter((w) => valid(w.a) && valid(w.b));
            const openings = list(floor.openings).filter(
                (w) => valid(w.a) && valid(w.b) && ['door', 'window'].includes(w.kind),
            );
            const rooms = list(floor.rooms).filter((room) => polygon(room.polygon));
            const labels = list(floor.labels).filter((label) => valid(label.point) && label.name);
            const details = list(floor.details).filter(
                (item) => Array.isArray(item.points) && item.points.length >= 2 && item.points.every(valid),
            );
            const wallSolids = list(floor.wallSolids).filter((w) => polygon(w.outer));
            const solids = wallSolids.length ? wallSolids : ringsToSolids(floor.wallRings);
            const points = [
                ...walls.flatMap((w) => [w.a, w.b]),
                ...openings.flatMap((w) => [w.a, w.b]),
                ...solids.flatMap((w) => w.outer),
                ...rooms.flatMap((room) => room.polygon),
            ];
            if (points.length < 2) return null;
            let minX = Infinity,
                maxX = -Infinity,
                minY = Infinity,
                maxY = -Infinity;
            for (const p of points) {
                minX = Math.min(p[0], minX);
                maxX = Math.max(p[0], maxX);
                minY = Math.min(p[1], minY);
                maxY = Math.max(p[1], maxY);
            }
            const w = maxX - minX,
                d = maxY - minY,
                span = Math.max(w, d);
            return span > 0
                ? {
                      ...floor,
                      walls,
                      openings,
                      rooms,
                      labels,
                      details,
                      solids,
                      w,
                      d,
                      span,
                      cx: (minX + maxX) / 2,
                      cy: (minY + maxY) / 2,
                  }
                : null;
        })
        .filter(Boolean);
    if (!floors.length) throw new Error('No usable floor geometry was found.');
    const stage = byId('stage'),
        labelRoot = byId('labels');
    const renderer = new WebGLRenderer({ antialias: true, alpha: true });
    renderer.setPixelRatio(Math.min(2, devicePixelRatio));
    stage.append(renderer.domElement);
    const scene = new Scene(),
        viewerCamera = new PerspectiveCamera(40, 1, 0.1, 1000),
        orbit = new OrbitControls(viewerCamera, renderer.domElement);
    orbit.enableDamping = true;
    orbit.dampingFactor = 0.09;
    orbit.minDistance = 2;
    orbit.maxDistance = 280;
    orbit.maxPolarAngle = Math.PI * 0.48;
    const mesh = (color, opacity) =>
        new MeshBasicMaterial({
            color,
            opacity,
            side: DoubleSide,
            transparent: opacity < 1,
            depthWrite: opacity >= 1,
        });
    const material = {
        wall: mesh(0xd5e1eb, 0.12),
        floor: mesh(0xf9f5eb, 0.67),
        glazing: mesh(0x58bfde, 0.075),
    };
    const lines = {
        wall: new LineBasicMaterial({ color: 0x263d57, opacity: 0.78, transparent: true }),
        reveal: new LineBasicMaterial({ color: 0x5a7895, opacity: 0.48, transparent: true }),
        door: new LineBasicMaterial({ color: 0xca8137, opacity: 0.85, transparent: true }),
        window: new LineBasicMaterial({ color: 0x258eb8, opacity: 0.87, transparent: true }),
        fixtures: new LineBasicMaterial({ color: 0x6c86a0, opacity: 0.65, transparent: true }),
        furniture: new LineBasicMaterial({ color: 0x9aaebf, opacity: 0.65, transparent: true }),
        stairs: new LineBasicMaterial({ color: 0x5e7896, opacity: 0.74, transparent: true }),
    };
    let group,
        active,
        labels = [],
        radius = 8;
    const projected = new Vector3();
    const layerButton = byId('pilot-layer-button'),
        layerMenu = byId('pilot-layer-menu');
    const labelLayer = byId('pilot-label-layer'),
        detailLayer = byId('pilot-detail-layer');
    let detailGroup;
    function showLayerMenu(open) {
        layerMenu.hidden = !open;
        layerButton.classList.toggle('active', open);
        layerButton.setAttribute('aria-expanded', String(open));
    }
    layerButton.addEventListener('click', () => showLayerMenu(layerMenu.hidden));
    labelLayer.addEventListener('change', () =>
        labelRoot.classList.toggle('layers-hidden', !labelLayer.checked),
    );
    detailLayer.addEventListener('change', () => {
        detailGroup.visible = detailLayer.checked;
    });
    document.addEventListener('pointerdown', (event) => {
        if (!layerMenu.hidden && !layerMenu.contains(event.target) && !layerButton.contains(event.target))
            showLayerMenu(false);
    });
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') return;
        if (!layerMenu.hidden) {
            showLayerMenu(false);
            layerButton.focus();
        } else if (window.parent !== window) {
            window.parent.postMessage('repro-3d-plan:escape', '*');
        }
    });
    byId('pilot-address').textContent = String(model.address || '3D Plan');
    stage.setAttribute('aria-label', '3D model of ' + String(model.address || 'the property'));
    byId('pilot-location').textContent = [model.city, model.state].filter(Boolean).join(', ');
    byId('pilot-levels').textContent = floors.length + (floors.length === 1 ? ' level' : ' levels');
    document.title = (model.address || 'Property') + ' · 3D Plan';
    const resize = () => {
        const w = Math.max(1, stage.clientWidth),
            h = Math.max(1, stage.clientHeight);
        renderer.setSize(w, h);
        viewerCamera.aspect = w / h;
        viewerCamera.updateProjectionMatrix();
    };
    function fit() {
        const angle = (40 * Math.PI) / 180,
            limit = Math.min(angle, 2 * Math.atan(Math.tan(angle / 2) * viewerCamera.aspect));
        const distance = Math.min(220, radius / Math.sin(limit / 2));
        orbit.target.set(0, 0.35, 0);
        viewerCamera.position
            .copy(orbit.target)
            .add(new Vector3(0.69, 0.97, 1).normalize().multiplyScalar(distance));
        orbit.update();
    }
    function meta(floor, estimated) {
        const aside = byId('pilot-source');
        aside.replaceChildren();
        if (model.source) {
            const row = make('div');
            row.append(make('b', 'Source floor plan'), document.createTextNode(String(model.source)));
            aside.append(row);
        }
        const row = make('div', null, estimated ? 'pilot-estimate' : null);
        row.append(make('b', estimated ? 'Estimated wall height' : 'Source wall height'));
        if (model.scale?.unit === 'meters' && floor.heightMeters > 0)
            row.append(
                (floor.heightMeters * 3.28084).toFixed(1) + ' ft' + (estimated ? ' for visualization.' : ''),
            );
        else row.append('Proportional model. Vertical dimensions are illustrative.');
        aside.append(row);
        if (floor.openings.length) {
            const hint = make('div');
            hint.append(
                make('b', 'Doors and windows'),
                document.createTextNode(
                    'Opening locations follow the 2D plan. Unrecorded heights are illustrative.',
                ),
            );
            aside.append(hint);
        }
    }
    function display(floor) {
        if (group) {
            group.traverse((child) => child.geometry?.dispose());
            scene.remove(group);
        }
        active = floor;
        labelRoot.replaceChildren();
        labels = [];
        group = new Group();
        scene.add(group);
        detailGroup = new Group();
        detailGroup.visible = detailLayer.checked;
        group.add(detailGroup);
        const factor = 12 / floor.span,
            xy = (p) => [(p[0] - floor.cx) * factor, (p[1] - floor.cy) * factor];
        const sourceHeight = model.scale?.unit === 'meters' && floor.heightMeters > 0;
        const height = sourceHeight
            ? floor.heightMeters * factor
            : floor.heightProportional > 0
              ? floor.heightProportional * factor
              : 2.05;
        function shape(points) {
            const result = new Shape();
            points.forEach((p, i) => {
                const [x, y] = xy(p);
                i ? result.lineTo(x, y) : result.moveTo(x, y);
            });
            result.closePath();
            return result;
        }
        function add(geometry, kind, outlined = true) {
            group.add(new Mesh(geometry, material[kind]));
            if (outlined) group.add(new LineSegments(new EdgesGeometry(geometry, 24), lines[kind]));
        }
        function upright(segment, bottom, top, kind) {
            const [ax, ay] = xy(segment.a),
                [bx, by] = xy(segment.b),
                length = Math.hypot(bx - ax, by - ay);
            if (length < 0.006) return;
            const geo = new BoxGeometry(length, top - bottom, kind === 'wall' ? 0.018 : 0.04);
            geo.rotateY(Math.atan2(by - ay, bx - ax));
            geo.translate((ax + bx) / 2, (bottom + top) / 2, -(ay + by) / 2);
            add(geo, kind);
        }
        for (const room of floor.rooms) {
            if (['void', 'outdoor', 'exterior'].includes(String(room.category || '').toLowerCase())) continue;
            const surface = new ShapeGeometry(shape(room.polygon));
            surface.rotateX(-Math.PI / 2);
            surface.translate(0, -0.012, 0);
            add(surface, 'floor', false);
        }
        function lineMesh(paths, kind, target = group) {
            if (!paths.length) return;
            const geo = new BufferGeometry();
            geo.setAttribute(
                'position',
                new Float32BufferAttribute(
                    paths.flatMap((path) =>
                        path.flatMap((point, index) => (index ? [...path[index - 1], ...point] : [])),
                    ),
                    3,
                ),
            );
            target.add(new LineSegments(geo, lines[kind]));
        }
        const rings = floor.solids.flatMap((solid) => [solid.outer, ...list(solid.holes).filter(polygon)]);
        const sourceAt = (opening, ratio, normalDistance = 0) => {
            return [
                opening.a[0] + opening.dx * ratio + opening.nx * normalDistance,
                opening.a[1] + opening.dy * ratio + opening.ny * normalDistance,
            ];
        };
        function openingSpec(item) {
            const dx = item.b[0] - item.a[0],
                dy = item.b[1] - item.a[1],
                length = Math.hypot(dx, dy);
            if (length < 0.002) return null;
            const nx = -dy / length,
                ny = dx / length,
                mid = [(item.a[0] + item.b[0]) / 2, (item.a[1] + item.b[1]) / 2];
            const limit = model.scale?.unit === 'meters' ? 0.56 : floor.span * 0.05;
            let near = -limit * 0.29,
                far = limit * 0.29,
                depthSource = 'fallback';
            if (polygon(item.footprint)) {
                const distances = item.footprint.map((p) => (p[0] - mid[0]) * nx + (p[1] - mid[1]) * ny);
                near = Math.min(...distances);
                far = Math.max(...distances);
                depthSource = 'footprint';
            } else {
                const crossings = [];
                for (const ring of rings) {
                    for (let i = 0; i < ring.length; i++) {
                        const p = ring[i],
                            q = ring[(i + 1) % ring.length],
                            ex = q[0] - p[0],
                            ey = q[1] - p[1];
                        const cross = nx * ey - ny * ex;
                        if (Math.abs(cross) < 1e-8) continue;
                        const cx = p[0] - mid[0],
                            cy = p[1] - mid[1],
                            segment = (cx * ny - cy * nx) / cross;
                        const distance = (cx * ey - cy * ex) / cross;
                        if (segment >= -1e-7 && segment <= 1 + 1e-7 && Math.abs(distance) < limit)
                            crossings.push(distance);
                    }
                }
                const before = crossings.filter((d) => d < -0.002),
                    after = crossings.filter((d) => d > 0.002);
                if (before.length && after.length) {
                    near = Math.max(...before);
                    far = Math.min(...after);
                    depthSource = 'boundary';
                }
            }
            const pad = model.scale?.unit === 'meters' ? 0.028 : floor.span * 0.003;
            const kind = item.kind;
            const measuredSill = sourceHeight && Number.isFinite(item.sillMeters) && item.sillMeters >= 0;
            const measuredHead =
                sourceHeight && Number.isFinite(item.headHeightMeters) && item.headHeightMeters > 0;
            const measuredSize = sourceHeight && Number.isFinite(item.heightMeters) && item.heightMeters > 0;
            let bottom = kind === 'door' ? 0 : measuredSill ? item.sillMeters * factor : height * 0.37;
            bottom = Math.max(0, Math.min(bottom, height * 0.82));
            let top = measuredHead
                ? item.headHeightMeters * factor
                : measuredSize
                  ? bottom + item.heightMeters * factor
                  : height * (kind === 'door' ? 0.78 : 0.83);
            top = Math.min(height - 0.035, Math.max(bottom + 0.06, top));
            const opening = { ...item, dx, dy, nx, ny, length, near, far, bottom, top, depthSource };
            const endPad = Math.min(0.018 / length, 0.014);
            opening.cut = [
                [
                    sourceAt(opening, -endPad, near - pad),
                    sourceAt(opening, 1 + endPad, near - pad),
                    sourceAt(opening, 1 + endPad, far + pad),
                    sourceAt(opening, -endPad, far + pad),
                ],
            ];
            return opening;
        }
        const openings = floor.openings.map(openingSpec).filter(Boolean);
        function world(source, y) {
            const [x, z] = xy(source);
            return [x, y, -z];
        }
        function wallBand(polygons, low, high) {
            const outlines = [];
            for (const poly of polygons) {
                const outline = shape(poly[0]);
                outline.holes = poly.slice(1).filter(polygon).map(shape);
                const slab = new ExtrudeGeometry(outline, {
                    depth: high - low,
                    bevelEnabled: false,
                    curveSegments: 1,
                });
                slab.rotateX(-Math.PI / 2);
                slab.translate(0, low, 0);
                group.add(new Mesh(slab, material.wall));
                for (const ring of poly) {
                    const path = ring.filter(
                        (p, i) => i === 0 || Math.hypot(p[0] - ring[i - 1][0], p[1] - ring[i - 1][1]) > 1e-7,
                    );
                    if (path.length < 3) continue;
                    if (path[0][0] === path.at(-1)[0] && path[0][1] === path.at(-1)[1]) path.pop();
                    if (low === 0) outlines.push([...path, path[0]].map((p) => world(p, low)));
                    if (Math.abs(high - height) < 1e-7)
                        outlines.push([...path, path[0]].map((p) => world(p, high)));
                    for (let i = 0; i < path.length; i++) {
                        const a = path[(i + path.length - 1) % path.length],
                            p = path[i],
                            b = path[(i + 1) % path.length];
                        const u = [a[0] - p[0], a[1] - p[1]],
                            v = [b[0] - p[0], b[1] - p[1]];
                        const cosine = (u[0] * v[0] + u[1] * v[1]) / (Math.hypot(...u) * Math.hypot(...v));
                        if (cosine > -0.97) outlines.push([world(p, low), world(p, high)]);
                    }
                }
            }
            lineMesh(outlines, 'wall');
        }
        let wallCutFallback = false;
        if (floor.solids.length) {
            const subject = floor.solids.map((solid) => [solid.outer, ...list(solid.holes).filter(polygon)]);
            const heights = [
                ...new Set([0, height, ...openings.flatMap((item) => [item.bottom, item.top])]),
            ].sort((a, b) => a - b);
            let bands = [];
            try {
                for (let i = 1; i < heights.length; i++) {
                    const low = heights[i - 1],
                        high = heights[i];
                    if (high - low < 0.0001) continue;
                    const middle = (low + high) / 2;
                    const cuts = openings
                        .filter((item) => middle > item.bottom && middle < item.top)
                        .map((item) => [item.cut]);
                    const polygons = cuts.length ? polygonClipping.difference(subject, ...cuts) : subject;
                    bands.push({ polygons, low, high });
                }
            } catch (error) {
                bands = [{ polygons: subject, low: 0, high: height }];
                wallCutFallback = true;
                console.warn('Opening cut fell back to source contours.', error);
            }
            for (const band of bands) wallBand(band.polygons, band.low, band.high);
        } else floor.walls.forEach((segment) => upright(segment, 0, height, 'wall'));
        for (const item of openings) {
            const frame = (depth) => [
                world(sourceAt(item, 0, depth), item.bottom),
                world(sourceAt(item, 0, depth), item.top),
                world(sourceAt(item, 1, depth), item.top),
                world(sourceAt(item, 1, depth), item.bottom),
            ];
            const front = frame(item.near),
                back = frame(item.far);
            const close = (path) => (item.kind === 'window' ? [...path, path[0]] : path);
            lineMesh([close(front), close(back)], item.kind);
            lineMesh(
                front.map((p, i) => [p, back[i]]),
                'reveal',
            );
            if (item.kind === 'window') {
                const panel = frame((item.near + item.far) / 2),
                    geo = new BufferGeometry();
                geo.setAttribute(
                    'position',
                    new Float32BufferAttribute(
                        [0, 1, 2, 0, 2, 3].flatMap((i) => panel[i]),
                        3,
                    ),
                );
                group.add(new Mesh(geo, material.glazing));
            }
        }
        for (const style of ['fixtures', 'furniture', 'stairs']) {
            const footprints = floor.details
                .filter((item) => {
                    const kind = String(item.kind || '').toLowerCase();
                    return (
                        (kind.startsWith('stair')
                            ? 'stairs'
                            : kind === 'furniture'
                              ? 'furniture'
                              : 'fixtures') === style
                    );
                })
                .map((item) =>
                    (item.closed ? [...item.points, item.points[0]] : item.points).map((p) =>
                        world(p, 0.035),
                    ),
                );
            lineMesh(footprints, style, detailGroup);
        }
        const names = floor.labels.length
            ? floor.labels
            : floor.rooms
                  .filter(
                      (room) =>
                          room.name &&
                          !['void', 'outdoor', 'exterior'].includes(
                              String(room.category || '').toLowerCase(),
                          ),
                  )
                  .map((room) => ({
                      name: room.name,
                      point: centroid(room.polygon),
                      dimensions: room.dimensions,
                  }));
        for (const entry of names) {
            if (/^(room|unknown|unlabeled|void)$/i.test(String(entry.name))) continue;
            const [x, y] = xy(entry.point);
            const node = make('span', String(entry.name), 'pilot-room-label');
            labelRoot.append(node);
            if (typeof entry.dimensions === 'string' && entry.dimensions.trim())
                node.append(make('small', entry.dimensions, 'pilot-room-dim'));
            const importance = /^(hall|clo|closet|linen|pantry|storage|cl|util)/i.test(String(entry.name))
                ? 0
                : 1;
            labels.push({
                node,
                world: new Vector3(x, Math.min(0.42, height * 0.22), -y),
                importance,
                width: node.offsetWidth,
                height: node.offsetHeight,
            });
        }
        labels.sort((a, b) => b.importance - a.importance || b.width - a.width);
        for (const kind of ['door', 'window'])
            byId(kind + '-key').hidden = !floor.openings.some((item) => item.kind === kind);
        for (const button of byId('pilot-floors').children) {
            const current = button.dataset.floor === String(floor.id);
            button.classList.toggle('selected', current);
            button.setAttribute('aria-pressed', String(current));
        }
        meta(floor, !sourceHeight || floor.heightEstimated !== false);
        byId('height-note').hidden =
            !!sourceHeight &&
            floor.heightEstimated === false &&
            floor.openings.every((item) => Number.isFinite(item.heightMeters));
        radius = Math.hypot(floor.w, floor.d) * factor * 0.47 + height * 0.34;
        resize();
        fit();
        window.plan3dViewer = {
            state: 'ready',
            floorId: String(floor.id),
            walls: floor.walls.length,
            wallSolids: floor.solids.length,
            openings: openings.length,
            openingsWithSourceDepth: openings.filter((item) => item.depthSource !== 'fallback').length,
            rooms: floor.rooms.length,
            labels: labels.length,
            details: floor.details.length,
            wallCutFallback,
        };
    }
    floors.forEach((floor, index) => {
        const button = make('button', null, 'floor');
        button.type = 'button';
        button.dataset.floor = String(floor.id);
        const numberLabel = make('span', String(index + 1).padStart(2, '0'), 'level');
        numberLabel.setAttribute('aria-hidden', 'true');
        const names = make('span');
        names.append(make('strong', floor.name || 'Floor ' + (index + 1), 'pilot-name'));
        if (floor.areaSqft > 0)
            names.append(make('small', number.format(floor.areaSqft) + ' sq ft finished'));
        const arrow = make('span', '›', 'arrow');
        arrow.setAttribute('aria-hidden', 'true');
        button.append(numberLabel, names, arrow);
        button.addEventListener('click', () => display(floor));
        byId('pilot-floors').append(button);
    });
    new ResizeObserver(() => {
        resize();
        if (active) fit();
    }).observe(stage);
    document.querySelectorAll('[data-mode]').forEach((button) =>
        button.addEventListener('click', () => {
            const solid = button.dataset.mode === 'solid';
            material.wall.opacity = solid ? 0.8 : 0.12;
            material.wall.transparent = !solid;
            material.wall.depthWrite = solid;
            material.wall.needsUpdate = true;
            document.querySelectorAll('[data-mode]').forEach((item) => {
                item.classList.toggle('selected', item === button);
                item.setAttribute('aria-pressed', String(item === button));
            });
        }),
    );
    document.querySelectorAll('[data-zoom]').forEach((button) =>
        button.addEventListener('click', () => {
            const v = viewerCamera.position.clone().sub(orbit.target),
                distance = Math.max(
                    orbit.minDistance,
                    Math.min(orbit.maxDistance, v.length() * (button.dataset.zoom === 'in' ? 0.83 : 1.2)),
                );
            viewerCamera.position.copy(orbit.target).add(v.normalize().multiplyScalar(distance));
            orbit.update();
        }),
    );
    byId('reset').addEventListener('click', fit);
    function draw() {
        requestAnimationFrame(draw);
        orbit.update();
        renderer.render(scene, viewerCamera);
        const visible = [];
        const w = stage.clientWidth,
            h = stage.clientHeight;
        for (const label of labels) {
            projected.copy(label.world).project(viewerCamera);
            const x = (projected.x * 0.5 + 0.5) * w,
                y = (-projected.y * 0.5 + 0.5) * h;
            const margin = 2,
                bounds = [
                    x - label.width / 2 - margin,
                    y - label.height / 2 - margin,
                    x + label.width / 2 + margin,
                    y + label.height / 2 + margin,
                ];
            const overlaps = visible.some(
                (p) => p[0] < bounds[2] && p[1] < bounds[3] && p[2] > bounds[0] && p[3] > bounds[1],
            );
            label.node.hidden =
                projected.z > 1 ||
                bounds[0] < 0 ||
                bounds[1] < 0 ||
                bounds[2] > w ||
                bounds[3] > h ||
                overlaps;
            if (!label.node.hidden) {
                label.node.style.left = x + 'px';
                label.node.style.top = y + 'px';
                visible.push(bounds);
            }
        }
    }
    display(floors.find((floor) => String(floor.id) === String(model.defaultFloorId)) || floors[0]);
    byId('pilot-notice').hidden = true;
    requestAnimationFrame(draw);
}
try {
    initialize(JSON.parse(byId('pilot-model').textContent));
} catch {
    byId('pilot-notice').textContent = '3D Plan is unavailable. You can still open the 2D floor plan.';
    window.plan3dViewer = { state: 'error' };
}
