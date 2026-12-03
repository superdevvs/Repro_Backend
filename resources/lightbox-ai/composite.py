"""Local, queue-only Lightbox composition. Requires Pillow, NumPy and OpenCV with SIFT."""
import argparse
import json
import math
import sys
from pathlib import Path

import cv2
import numpy as np
from PIL import Image, ImageDraw, ImageOps
from exterior import changed_fixtures, ellipse, illuminated_panes, open_sky, window_light
from preset_styles import GOLDEN, GRASS, TWILIGHT, finish_lighting
from sky_matte import SKY_MATTE_VERSION, native_matte


class Hold(Exception):
    """A photo or its registration cannot be used without corrupting source detail."""


def read_photo(path):
    with Image.open(path) as photo:
        if photo.format not in ("JPEG", "PNG", "WEBP") or photo.width * photo.height > 100_000_000:
            raise Hold("format")
        if max(photo.size) >= 32767 or min(photo.size) < 48:
            raise Hold("format")
        if "A" in photo.getbands() or "transparency" in photo.info:
            if photo.convert("RGBA").getchannel("A").getextrema()[0] != 255:
                raise Hold("format")
        return ImageOps.exif_transpose(photo).convert("RGB")


def scaled_size(size, maximum):
    scale = min(1, maximum / max(size))
    return tuple(max(1, round(dimension * scale)) for dimension in size)


def points(regions, width, height):
    contours = []
    for region in regions:
        polygon = np.asarray(region, dtype=np.float64)
        if polygon.ndim != 2 or polygon.shape[1] != 2 or not 3 <= len(polygon) <= 256:
            raise Hold("region")
        if not np.isfinite(polygon).all() or polygon.min() < 0 or polygon.max() > 1:
            raise Hold("region")
        contour = np.rint(polygon * [width - 1, height - 1]).astype(np.int32)
        if abs(cv2.contourArea(contour)) < 1:
            raise Hold("region")
        contours.append(contour)
    return contours


def fill_union(shape, contours, offset=(0, 0)):
    mask = np.zeros(shape, np.uint8)
    # Filling separate contours keeps the intersection of overlapping user regions selected.
    for contour in contours:
        cv2.fillPoly(mask, [contour], 255, offset=offset)
    return mask


def features(image, size, mask=None):
    rgb = np.asarray(image.resize(size, Image.Resampling.LANCZOS))
    gray = cv2.cvtColor(rgb, cv2.COLOR_RGB2GRAY)
    return cv2.SIFT_create(nfeatures=8000, contrastThreshold=.022).detectAndCompute(gray, mask)


def scale_matrix(old_size, new_size, *, pixel_centers=False):
    scale = np.diag([new_size[0] / old_size[0], new_size[1] / old_size[1], 1.0])
    if pixel_centers:
        # Pillow samples (x + .5) * scale - .5 during a resize.
        scale[:2, 2] = (np.diag(scale)[:2] - 1) / 2
    return scale


def registration(source, guide, regions, lawn=None, *, pixel_centers=False):
    width, height = size = scaled_size(source.size, 1400)
    if abs(math.log((source.width / source.height) / (guide.width / guide.height))) > .035:
        raise Hold("alignment")
    protected = None
    if lawn is not None:
        selected = np.array(lawn.resize(size, Image.Resampling.NEAREST))
        protected = np.uint8(selected <= 8) * 255
    elif regions:
        edited = fill_union((height, width), points(regions, width, height))
        protected = cv2.bitwise_not(cv2.dilate(edited, np.ones((7, 7), np.uint8)))
    source_keys, source_desc = features(source, size, protected)
    guide_keys, guide_desc = features(guide, size)
    if source_desc is None or guide_desc is None or min(len(source_keys), len(guide_keys)) < 24:
        raise Hold("alignment")

    candidates = cv2.BFMatcher().knnMatch(guide_desc, source_desc, k=2)
    matches = sorted((m for m, n in candidates if m.distance < .72 * n.distance), key=lambda m: m.distance)
    unique = {}
    for match in matches:
        unique.setdefault(match.trainIdx, match)
    if len(unique) < 24:
        raise Hold("alignment")
    a = np.float32([guide_keys[m.queryIdx].pt for m in unique.values()])
    b = np.float32([source_keys[m.trainIdx].pt for m in unique.values()])
    H, inliers = cv2.findHomography(a, b, cv2.RANSAC, 3, maxIters=3500, confidence=.999)
    if H is None or not np.isfinite(H).all():
        raise Hold("alignment")
    good = inliers.ravel().astype(bool)
    if good.sum() < 22 or good.mean() < .45:
        raise Hold("alignment")
    residual = np.linalg.norm(cv2.perspectiveTransform(a[good, None], H)[:, 0] - b[good], axis=1)
    hull = cv2.contourArea(cv2.convexHull(b[good])) / (width * height)
    if hull < .075 or np.median(residual) > 1.65:
        raise Hold("alignment")
    frame = np.float32([[0, 0], [width - 1, 0], [width - 1, height - 1], [0, height - 1]])
    corners = cv2.perspectiveTransform(frame[:, None], H)[:, 0]
    movement = np.linalg.norm(corners - frame, axis=1)
    sides = np.linalg.norm(np.roll(corners, -1, axis=0) - corners, axis=1)
    original_sides = np.linalg.norm(np.roll(frame, -1, axis=0) - frame, axis=1)
    if (not cv2.isContourConvex(corners) or movement.max() > .055 * max(size)
            or np.any(np.abs(sides / original_sides - 1) > .085)):
        raise Hold("alignment")
    source_to_work = scale_matrix(source.size, size, pixel_centers=pixel_centers)
    guide_to_work = scale_matrix(guide.size, size, pixel_centers=pixel_centers)
    return np.linalg.inv(source_to_work) @ H @ guide_to_work


def inward_alpha(mask, feather, frame_edges=(False, False, False, False)):
    padded = cv2.copyMakeBorder(mask, 1, 1, 1, 1, cv2.BORDER_CONSTANT, value=0)
    left, top, right, bottom = frame_edges
    if left:
        padded[:, 0] = padded[:, 1]
    if right:
        padded[:, -1] = padded[:, -2]
    if top:
        padded[0] = padded[1]
    if bottom:
        padded[-1] = padded[-2]
    distance = cv2.distanceTransform(padded, cv2.DIST_L2, 5)[1:-1, 1:-1]
    return np.clip(distance / feather, 0, 1)


def compose_regions(source, guide, matrix, regions, selection=None, *, soft=False, destination=None, feather=None,
                    frame_slack=0, object_edges=False):
    """Match original coordinates. Feather inward only; alpha outside is always zero."""
    source_out = source.copy() if destination is None else destination
    donor = np.asarray(guide)
    if selection is None:
        contours = points(regions, *source.size)
        left, top, width, height = cv2.boundingRect(np.concatenate(contours))
        if object_edges:
            # A room-sized feather leaves thin personal items partially visible. Store each
            # region's blending radius directly in the union; overlaps stay selected.
            full_mask = np.zeros((height, width), np.uint8)
            for contour in sorted(contours, key=cv2.contourArea, reverse=True):
                _, _, cw, ch = cv2.boundingRect(contour)
                radius = max(1, min(feather, round(min(cw, ch) * .055)))
                cv2.fillPoly(full_mask, [contour], radius, offset=(-left, -top))
        else:
            full_mask = fill_union((height, width), contours, (-left, -top))
    else:
        box = selection.getbbox()
        if not box:
            raise Hold("region")
        left, top, right, bottom = box
        width, height = right - left, bottom - top
        full_mask = np.asarray(selection.crop(box))
    if feather is None:
        feather = max(1, min(8, round(max(source.size) / 650)))
    # Rasterize once in source coordinates; clipping and redrawing a contour per strip moves some edge pixels.
    inverse = np.linalg.inv(matrix)
    for y in range(top, top + height, 256):
        bottom = min(y + 256, top + height)
        start = max(top, y - feather - 2)
        end = min(top + height, bottom + feather + 2)
        mask = full_mask[start - top:end - top]
        if not mask.any():
            continue
        if soft:
            alpha = mask[y - start:bottom - start].astype(np.float32) / 255
        else:
            frame_edges = (left == 0, start == 0, left + width == source.width, end == source.height)
            radius = np.maximum(1, mask) if object_edges else feather
            alpha = inward_alpha(mask, radius, frame_edges if frame_slack else (False,) * 4)[y - start:bottom - start]
        selected = alpha > 0
        if not selected.any():
            continue
        mapped = inverse @ np.array([[1, 0, left], [0, 1, y], [0, 0, 1]])
        sy, sx = np.where(selected)
        coords = cv2.perspectiveTransform(np.column_stack([sx, sy]).astype(np.float32)[:, None], mapped)[:, 0]
        slack = np.asarray(guide.size) * frame_slack
        if (coords < -.5 - slack).any() or (coords > np.asarray(guide.size) - .5 + slack).any():
            raise Hold("region")
        aligned = cv2.warpPerspective(donor, mapped, (width, bottom-y), flags=cv2.INTER_LINEAR | cv2.WARP_INVERSE_MAP,
                                      borderMode=cv2.BORDER_REPLICATE)
        box = (left, y, left + width, bottom)
        source_tile = np.array(source_out.crop(box))
        weight = alpha[selected, None]
        source_tile[selected] = np.rint(source_tile[selected] * (1-weight) + aligned[selected] * weight).astype(np.uint8)
        source_out.paste(Image.fromarray(source_tile), box)
    return source_out


def linear(rgb):
    rgb = rgb.astype(np.float32) / 255
    return np.where(rgb <= .04045, rgb / 12.92, ((rgb + .055) / 1.055) ** 2.4)


def blur(a, sigma):
    return cv2.GaussianBlur(a, (0, 0), sigma)


def sample_strip(field, size, top, bottom):
    height, width = field.shape[:2]
    xmap = (np.arange(size[0], dtype=np.float32) + .5) * (width / size[0]) - .5
    ymap = (np.arange(top, bottom, dtype=np.float32) + .5) * (height / size[1]) - .5
    x, y = np.meshgrid(xmap.astype(np.float32), ymap.astype(np.float32))
    return cv2.remap(field, x, y, cv2.INTER_LINEAR, borderMode=cv2.BORDER_REPLICATE)


def light_falloff(mask):
    """Overlapping light changes decay continuously according to the size of each removed object."""
    count, labels, stats, _ = cv2.connectedComponentsWithStats(mask)
    influence = np.zeros(mask.shape, np.float32)
    height, width = mask.shape
    scale = max(mask.shape)
    for label in range(1, count):
        x, y, w, h, area = stats[label]
        reach = np.clip(1.8 * math.sqrt(area), max(3, .035 * scale), max(5, .28 * scale))
        pad = math.ceil(reach) + 1
        box = np.s_[max(0, y-pad):min(height, y+h+pad), max(0, x-pad):min(width, x+w+pad)]
        distance = cv2.distanceTransform(np.uint8(labels[box] != label), cv2.DIST_L2, 5)
        t = np.clip(1 - distance / reach, 0, 1)
        np.maximum(influence[box], t*t*(3-2*t), out=influence[box])
    return influence


def compose_declutter(source, guide, matrix, regions):
    """Replace the marked objects. Transfer only smooth, locally supported light changes around them."""
    width, height = size = scaled_size(source.size, 1024)
    source_s = np.float32(source.resize(size, Image.Resampling.LANCZOS))
    guide_size = scaled_size(guide.size, 1024)
    guide_s = np.uint8(guide.resize(guide_size, Image.Resampling.LANCZOS))
    transform = scale_matrix(source.size, size, pixel_centers=True) @ matrix @ np.linalg.inv(
        scale_matrix(guide.size, guide_size, pixel_centers=True))
    aligned = cv2.warpPerspective(guide_s, transform, size, borderMode=cv2.BORDER_REPLICATE)
    available = cv2.warpPerspective(np.ones(guide_s.shape[:2], np.uint8), transform, size,
                                    flags=cv2.INTER_NEAREST)
    # Ratio of display values preserves source grout, trim and fine texture when the lighting changes.
    gain = np.log((np.float32(aligned) + 16) / (source_s + 16))
    mask = fill_union((height, width), points(regions, width, height))
    influence = light_falloff(mask)
    remote = (influence < .06) & (available != 0)
    global_gain = np.median(gain[remote], axis=0) if remote.sum() > 100 else np.zeros(3, np.float32)
    gain -= global_gain
    # Estimate reflected light from unmarked surfaces only. Downweight changed geometry and
    # inconsistent pixels so an invented fixture cannot get imprinted onto the photographed wall.
    weights = np.float32((mask == 0) & (available != 0) & (np.abs(gain).max(axis=2) < .48))
    sigma = max(2, max(size) * .013)

    def smooth_gain(support):
        return blur(gain * support[..., None], sigma) / np.maximum(blur(support, sigma)[..., None], .001)

    initial = smooth_gain(weights)
    weights *= 1 / (1 + (np.max(np.abs(gain - initial), axis=2) / .048) ** 2)
    field = np.clip(smooth_gain(weights), -.35, .35)
    field *= influence[..., None]

    # Remap in strips. A native 40 MP listing photo never needs a full-size floating-point field.
    corrected = source.copy()
    for top in range(0, source.height, 128):
        end = min(source.height, top + 128)
        local_gain = sample_strip(field, source.size, top, end)
        if local_gain.any():
            box = (0, top, source.width, end)
            rgb = (np.float32(source.crop(box)) + 16) * np.exp(local_gain) - 16
            corrected.paste(Image.fromarray(np.uint8(np.rint(np.clip(rgb, 0, 255)))), box)
    levels = np.arange(256) + 16
    lookup = np.rint(np.clip(levels * np.exp(-global_gain[:, None]) - 16, 0, 255)).astype(np.uint8)
    normalized = guide.point(lookup.ravel().tolist())
    feather = max(2, round(.006 * max(source.size)))
    return compose_regions(source, normalized, matrix, regions, destination=corrected, feather=feather,
                           frame_slack=.004, object_edges=True)


def compose_lighting(source, guide, matrix):
    """Apply only smooth luminance/chroma gain. Donor pixels are never substituted."""
    width, height = size = scaled_size(source.size, 2400)
    source_s = np.array(source.resize(size, Image.Resampling.LANCZOS))
    guide_size = scaled_size(guide.size, 2400)
    guide_s = np.asarray(guide.resize(guide_size, Image.Resampling.LANCZOS))
    H = scale_matrix(source.size, size) @ matrix @ np.linalg.inv(scale_matrix(guide.size, guide_size))
    aligned = cv2.warpPerspective(guide_s, H, size, flags=cv2.INTER_LINEAR, borderMode=cv2.BORDER_REPLICATE)
    s, g = linear(source_s), linear(aligned)
    weights = np.float32([.2126, .7152, .0722])
    sy, gy = s @ weights, g @ weights
    ev = np.log2((blur(gy, 2.2) + .002) / (blur(sy, 2.2) + .002))
    ev = blur(cv2.medianBlur(np.clip(ev, -3, 3), 3), 3.5)
    ev = cv2.bilateralFilter(ev, 9, .18, 4)
    color = np.log2((g + .008) / (gy[..., None] + .008)) - np.log2((s + .008) / (sy[..., None] + .008))
    color = blur(np.clip(color, -1.2, 1.2), 13)
    paint = np.clip((46 - np.ptp(source_s.astype(np.float32), axis=2)) / 20, 0, 1)
    paint *= np.clip((source_s.mean(axis=2) - 102) / 46, 0, 1)
    color *= 1 - .23 * blur(paint.astype(np.float32), 9)[..., None]
    field = ev[..., None] + color
    available = cv2.warpPerspective(np.ones(guide_s.shape[:2], np.uint8), H, size, flags=cv2.INTER_NEAREST)
    if not available.all():
        # Extend measured illumination across the narrow uncovered edge. A fade
        # back to daylight produces a conspicuous bright frame at twilight.
        valid = cv2.erode(available, np.ones((9, 9), np.uint8)).astype(bool)
        _, labels = cv2.distanceTransformWithLabels(
            np.uint8(~valid), cv2.DIST_L2, 5, labelType=cv2.DIST_LABEL_PIXEL
        )
        measured = np.empty((int(labels.max()) + 1, 3), np.float32)
        measured[labels[valid]] = field[valid]
        field[~valid] = measured[labels[~valid]]
    # Strip-wise interpolation retains native detail without full-resolution floating-point frames.
    result = Image.new("RGB", source.size)
    for top in range(0, source.height, 192):
        end = min(source.height, top + 192)
        gain = sample_strip(field, source.size, top, end)
        box = (0, top, source.width, end)
        rgb = linear(np.asarray(source.crop(box))) * np.exp2(gain)
        peak = rgb.max(axis=2, keepdims=True)
        shoulder = .91 + .09 * (1 - np.exp(-np.maximum(peak - .91, 0) / .09))
        rgb *= np.where(peak > .91, shoulder, peak) / np.maximum(peak, 1e-8)
        encoded = np.where(rgb <= .0031308, 12.92 * rgb, 1.055 * np.maximum(rgb, 0) ** (1/2.4) - .055)
        tile = np.uint8(np.rint(np.clip(encoded, 0, 1) * 255))
        result.paste(Image.fromarray(tile), box)
    return result


def lawn_selection(size, regions, mask_path):
    if not mask_path and regions:
        mask = Image.new("L", size, 0)
        draw = ImageDraw.Draw(mask)
        for contour in points(regions, *size):
            draw.polygon([tuple(map(int, vertex)) for vertex in contour], fill=255)
        return mask
    if not mask_path:
        raise Hold("lawn")
    try:
        with Image.open(mask_path) as encoded:
            if (encoded.format != "PNG" or min(encoded.size) < 24 or encoded.width * encoded.height > 100_000_000
                    or abs(math.log((encoded.width / encoded.height) / (size[0] / size[1]))) > .01):
                raise Hold("lawn")
            if encoded.mode in ("1", "L") and "transparency" not in encoded.info:
                mask = encoded.convert("L")
            else:
                rgba = np.array(encoded.convert("RGBA"))
                if np.any(rgba[:, :, 3] != 255) or np.any(rgba[:, :, :2] != rgba[:, :, 1:3]):
                    raise Hold("lawn")
                mask = Image.fromarray(rgba[:, :, 0])
            # A source pixel mapped to black remains protected even with a lower-resolution segmentation.
            mask = mask.copy() if mask.size == size else mask.resize(size, Image.Resampling.NEAREST)
            if regions:
                draw = ImageDraw.Draw(mask)
                for contour in points(regions, *size):
                    draw.polygon([tuple(map(int, vertex)) for vertex in contour], fill=255)
            return mask
    except (OSError, Image.DecompressionBombError):
        raise Hold("lawn") from None


def read_sky_matte(mask_path, source_size):
    """Older SAM receipts have no marker and continue down the binary selection path."""
    if not mask_path:
        return None
    with Image.open(mask_path) as encoded:
        version = encoded.info.get("lightbox_sky_matte")
        if version is None:
            return None
        if (version != SKY_MATTE_VERSION or encoded.format != "PNG" or encoded.mode != "L"
                or "transparency" in encoded.info or max(encoded.size) > 1600 or min(encoded.size) < 24
                or abs(math.log((encoded.width / encoded.height) / (source_size[0] / source_size[1]))) > .01):
            raise Hold("region")
        return encoded.copy()


def sky_selection(source, mask, regions):
    matte = native_matte(source, mask)
    if regions:
        contours = points(regions, *source.size)
        x, y, width, height = cv2.boundingRect(np.concatenate(contours))
        binary = fill_union((height, width), contours, (-x, -y))
        feather = max(1, min(8, round(max(source.size) / 650)))
        for offset in range(0, height, 256):
            bottom = min(offset + 256, height)
            first, last = max(0, offset - feather - 2), min(height, bottom + feather + 2)
            manual = inward_alpha(binary[first:last], feather)[offset-first:bottom-first]
            box = (x, y+offset, x+width, y+bottom)
            mixed = np.maximum(np.asarray(matte.crop(box)), np.rint(255 * manual).astype(np.uint8))
            matte.paste(Image.fromarray(mixed), box)
    return matte


def turf_weight(rgb):
    red, green, blue = rgb.astype(np.float32).transpose(2, 0, 1)
    hue, sat, _ = cv2.cvtColor(rgb, cv2.COLOR_RGB2HSV).astype(np.float32).transpose(2, 0, 1)
    gray = cv2.cvtColor(rgb, cv2.COLOR_RGB2GRAY)
    local = gray.astype(np.float32) - cv2.medianBlur(gray, 9).astype(np.float32)
    ramp = lambda x: np.clip(x, 0, 1)
    orange_leaf = ramp((20.5-hue)/5) * ramp((sat-45)/50) * ramp((red-green-9)/22)
    pale_leaf = ramp((local-8)/22) * ramp((37-(green-blue))/22) * ramp((145-sat)/95)
    warm_leaf = ramp((local-17)/24) * ramp((26-hue)/7) * ramp((red-green+3)/24)
    debris = np.maximum.reduce([orange_leaf, pale_leaf, warm_leaf])
    # Neutral pavement, extremely dark fixtures and saturated orange leaf litter
    # cannot acquire color even if a broad user selection passes over them.
    turf = ramp((green-blue-1)/9) * ramp((sat-9)/16) * ramp((green-9)/21)
    turf *= np.where(debris > .77, 0, 1-debris)
    return turf


def validate_lawn(mask):
    sample = np.asarray(mask.resize(scaled_size(mask.size, 600), Image.Resampling.NEAREST))
    good = sample > 166
    if good.mean() < .0007 or good.mean() > .96 or good.sum() < .4 * (sample > 12).sum():
        raise Hold("lawn")


def compose_grass(source, guide, matrix, lawn, style="natural"):
    size = scaled_size(source.size, 1800)
    base = np.array(source.resize(size, Image.Resampling.LANCZOS))
    guide_size = scaled_size(guide.size, 1800)
    donor_small = np.asarray(guide.resize(guide_size, Image.Resampling.LANCZOS))
    H = scale_matrix(source.size, size) @ matrix @ np.linalg.inv(scale_matrix(guide.size, guide_size))
    donor = cv2.warpPerspective(donor_small, H, size, flags=cv2.INTER_LINEAR, borderMode=cv2.BORDER_REPLICATE)
    alpha = np.array(lawn.resize(size, Image.Resampling.NEAREST)).astype(np.float32) / 255
    good = alpha > .65
    sl = cv2.cvtColor(base.astype(np.float32)/255, cv2.COLOR_RGB2LAB)
    gl = cv2.cvtColor(donor.astype(np.float32)/255, cv2.COLOR_RGB2LAB)
    green = (gl[:, :, 1] < -8) & (gl[:, :, 2] > 7)
    confirmed = good & green & (turf_weight(base) > .35)
    if confirmed.sum() < max(64, .4 * good.sum()) or np.median((gl[:, :, 1]-sl[:, :, 1])[confirmed]) > -2.5:
        raise Hold("lawn")
    support = np.float32(confirmed)
    sigma = max(3., 10 * size[0] / 1400)
    weight = blur(support, sigma)
    delta = blur((gl-sl) * support[:, :, None], sigma) / np.maximum(weight[:, :, None], 1e-6)
    delta[:, :, 0] = np.clip(.69 * delta[:, :, 0], -24, 15)
    delta[:, :, 1] = np.clip(1.04 * delta[:, :, 1], -39, 0)
    delta[:, :, 2] = np.clip(delta[:, :, 2], -21, 17)
    if style != "natural":
        scale, offset = GRASS[style]
        adjustment = delta * (np.float32(scale) - 1) + np.float32(offset)
        # Taper additional colour on already bright blades, preserving sun reflections.
        headroom = np.clip((95 - sl[:, :, 0]) / 35, .25, 1)
        delta += adjustment * headroom[:, :, None]
    # An isolated surface which the guide cannot confirm as grass retains its source appearance.
    delta *= np.clip(weight / .16, 0, 1)[:, :, None]
    result = source.copy()
    feather = max(1., min(6., source.width / 700))
    halo = max(6, int(math.ceil(feather)))
    for top in range(0, source.height, 192):
        end = min(source.height, top+192)
        first, last = max(0, top-halo), min(source.height, end+halo)
        box = (0, first, source.width, last)
        mask = np.array(lawn.crop(box))
        if not mask.any():
            continue
        tile = np.array(source.crop(box))
        boundary = cv2.distanceTransform(np.uint8(mask > 0), cv2.DIST_L2, 5)
        effective = (mask.astype(np.float32)/255) * np.clip(boundary/feather, 0, 1) * turf_weight(tile)
        rows = slice(top-first, end-first)
        tile, effective = tile[rows], effective[rows]
        sampled = sample_strip(delta, source.size, top, end)
        lab = cv2.cvtColor(tile.astype(np.float32)/255, cv2.COLOR_RGB2LAB)
        adjusted = cv2.cvtColor(lab + sampled * effective[:, :, None], cv2.COLOR_LAB2RGB)
        pixels = np.rint(np.clip(adjusted, 0, 1)*255).astype(np.uint8)
        pixels[effective == 0] = tile[effective == 0]
        result.paste(Image.fromarray(pixels), (0, top))
    return result


def compose_exterior(source, guide, matrix, twilight):
    """Keep the generated sky and incident light. Restore registered photographed detail in selected areas."""
    width, height = size = scaled_size(guide.size, 1600)
    scale = max(.35, max(size) / 1600)
    photographed = np.asarray(source)
    to_working = scale_matrix(guide.size, size) @ np.linalg.inv(matrix)
    aligned = cv2.warpPerspective(photographed, to_working, size, flags=cv2.INTER_CUBIC,
                                  borderMode=cv2.BORDER_REPLICATE)
    guide_small = np.asarray(guide.resize(size, Image.Resampling.LANCZOS))
    fixtures, context = changed_fixtures(aligned, guide_small, twilight, scale)
    glass = illuminated_panes(aligned, guide_small, context) if twilight else np.zeros((height, width), np.uint8)
    if twilight:
        # Daytime ground shadows must never be restored. Use structural detail close to lit framing.
        fixtures = cv2.bitwise_and(fixtures, cv2.dilate(glass, ellipse(61, scale)))
    if not (fixtures.any() or glass.any()):
        return guide.copy()

    corners = np.float32([[0, 0], [source.width - 1, 0], [source.width - 1, source.height - 1], [0, source.height - 1]])
    region = cv2.perspectiveTransform(corners[None], to_working)[0]
    valid = np.zeros((height, width), np.uint8)
    cv2.fillConvexPoly(valid, np.rint(region).astype(np.int32), 255)
    valid = cv2.erode(valid, np.ones((7, 7), np.uint8)) == 255
    valid &= ~open_sky(aligned)
    fixture_alpha = blur(fixtures.astype(np.float32) / 255, max(.7, 1.25 * scale)) * valid
    glass_alpha = blur(glass.astype(np.float32) / 255, max(.7, 1.25 * scale)) * valid

    # Estimate illumination from unaffected surfaces beside each fixture, rather than copying generated text or shadows.
    ratio = np.log((guide_small.astype(np.float32) + 12) / (aligned.astype(np.float32) + 12))
    ratio = cv2.medianBlur(np.clip(ratio, -1.65, 1.65), 5)
    samples = (cv2.dilate(cv2.bitwise_or(fixtures, glass), np.ones((3, 3), np.uint8)) == 0).astype(np.float32)
    sigma = max(2, 12 * scale)
    support = blur(samples, sigma)[:, :, None]
    incident = blur(ratio * samples[:, :, None], sigma)
    gain = np.exp(np.where(support > .12, incident / np.maximum(support, .01), blur(ratio, sigma)))
    if glass.any():
        lit_color, original_level = window_light(aligned, guide_small, glass)

    result = guide.copy()
    for top in range(0, guide.height, 128):
        bottom = min(guide.height, top + 128)
        fixture = sample_strip(fixture_alpha, guide.size, top, bottom)[:, :, None]
        pane = sample_strip(glass_alpha, guide.size, top, bottom)[:, :, None]
        if not (fixture.any() or pane.any()):
            continue
        box = (0, top, guide.width, bottom)
        mapping = matrix @ np.array([[1, 0, 0], [0, 1, top], [0, 0, 1]])
        patch = cv2.warpPerspective(photographed, mapping, (guide.width, bottom - top),
                                    flags=cv2.INTER_CUBIC | cv2.WARP_INVERSE_MAP,
                                    borderMode=cv2.BORDER_REPLICATE).astype(np.float32)
        painted = np.array(guide.crop(box), dtype=np.float32)
        restored = (patch + 12) * sample_strip(gain, guide.size, top, bottom) - 12
        output = painted + fixture * (np.clip(restored, 0, 255) - painted)
        if pane.any():
            incident = sample_strip(lit_color, guide.size, top, bottom)
            level = sample_strip(original_level, guide.size, top, bottom)
            luminance = cv2.cvtColor(patch, cv2.COLOR_RGB2GRAY)
            relief = np.clip((luminance + 10) / (level + 10), .3, 3) ** .28
            illuminated = .90 * incident * relief[:, :, None]
            output += pane * (np.clip(illuminated, 0, 255) - output)
        result.paste(Image.fromarray(np.uint8(np.rint(np.clip(output, 0, 255)))), (0, top))
    return result


def main():
    parser = argparse.ArgumentParser()
    for name in ("mode", "source", "guide", "regions", "output"):
        parser.add_argument(name)
    parser.add_argument("mask", nargs="?")
    parser.add_argument("--style")
    args = parser.parse_args()
    mode = args.mode
    looks = {"grass": ("natural", GRASS), "lighting": ("classic", GOLDEN),
             "golden-exterior": ("classic", GOLDEN), "twilight-exterior": ("classic", TWILIGHT)}
    default_style, grades = looks.get(mode, (None, {}))
    style = args.style or default_style
    if style != default_style and style not in grades:
        raise Hold("style")
    cv2.setNumThreads(1)
    cv2.setRNGSeed(0)
    source, guide = read_photo(args.source), read_photo(args.guide)
    regions = json.loads(Path(args.regions).read_text(encoding="utf-8"))
    sky = mode in ("sky", "sky-proof")
    if not sky and (mode not in ("regions", "declutter", "lighting", "grass", "golden-exterior", "twilight-exterior") or (mode in ("regions", "declutter") and not regions)):
        raise Hold("region")
    mask_file = args.mask
    matte = read_sky_matte(mask_file, source.size) if sky else None
    if sky and max(guide.size) < max(source.size) and (mode == "sky-proof" or matte is None):
        source = source.resize(scaled_size(source.size, max(guide.size)), Image.Resampling.LANCZOS)
    if matte is not None:
        selection = sky_selection(source, matte, regions)
    else:
        selection = lawn_selection(source.size, regions, mask_file) if mode == "grass" or sky else None
    if mode == "grass":
        validate_lawn(selection)
    matrix = registration(source, guide, regions, selection, pixel_centers=mode == "declutter" or matte is not None)
    if mode == "regions" or sky:
        result = compose_regions(source, guide, matrix, regions, selection, soft=matte is not None)
        if mode == "sky-proof":
            # Keep a visible proof label even when the user's mask excludes the provider's watermark.
            label = Image.new("RGB", (142, 19), "#29252c")
            ImageDraw.Draw(label).text((6, 3), "AUTOENHANCE PREVIEW", fill="white")
            size = max(110, result.width // 4)
            label = label.resize((size, max(16, round(size * 19 / 142))), Image.Resampling.LANCZOS)
            result.paste(label, ((result.width - label.width) // 2, max(0, result.height - label.height - 8)))
    elif mode == "declutter":
        result = compose_declutter(source, guide, matrix, regions)
    elif mode == "grass":
        result = compose_grass(source, guide, matrix, selection, style)
    elif mode in ("golden-exterior", "twilight-exterior"):
        result = compose_exterior(source, guide, matrix, mode == "twilight-exterior")
    else:
        result = compose_lighting(source, guide, matrix)
    if mode != "grass" and style != default_style:
        finish_lighting(result, grades[style], protect_paint=mode == "lighting")
    result.save(args.output, "PNG", compress_level=4)


if __name__ == "__main__":
    try:
        main()
    except Hold as error:
        print(str(error))
        sys.exit(2)
    except (Image.UnidentifiedImageError, Image.DecompressionBombError, OSError):
        print("format")
        sys.exit(2)
