"""Locate compact architectural detail and newly illuminated panes in an aligned exterior."""
import cv2
import numpy as np


def ellipse(diameter, scale):
    radius = max(1, round((diameter - 1) * scale / 2))
    return cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (2 * radius + 1, 2 * radius + 1))


def architectural_context(gray, scale):
    """Intersect support from near-horizontal and near-vertical photographed line segments."""
    horizontal = np.zeros_like(gray)
    vertical = np.zeros_like(gray)
    lines = cv2.createLineSegmentDetector().detect(gray)[0]
    if lines is None:
        return np.zeros(gray.shape, dtype=bool)
    for x1, y1, x2, y2 in lines.reshape(-1, 4):
        dx, dy = abs(x2 - x1), abs(y2 - y1)
        if max(dx, dy) < max(7, gray.shape[1] * .008):
            continue
        if dy < .27 * dx:
            target = horizontal
        elif dx < .27 * dy:
            target = vertical
        else:
            continue
        cv2.line(target, (round(x1), round(y1)), (round(x2), round(y2)), 255, 2)
    neighborhood = ellipse(35, max(.7, scale))
    return (cv2.dilate(horizontal, neighborhood) > 0) & (cv2.dilate(vertical, neighborhood) > 0)


def normalized_contrast(gray, scale):
    gray = gray.astype(np.float32) / 255
    sigma = max(1, 7 * scale)
    mean = cv2.GaussianBlur(gray, (0, 0), sigma)
    variance = cv2.GaussianBlur(gray * gray, (0, 0), sigma) - mean * mean
    return (gray - mean) / (np.sqrt(np.maximum(variance, 0)) + .025)


def changed_fixtures(source, guide, twilight, scale):
    """Remove exposure from the comparison, then retain compact structural disagreements."""
    gray = cv2.cvtColor(source, cv2.COLOR_RGB2GRAY)
    guide_gray = cv2.cvtColor(guide, cv2.COLOR_RGB2GRAY)
    context = architectural_context(gray, scale)
    difference = np.abs(normalized_contrast(gray, scale) - normalized_contrast(guide_gray, scale))
    difference = cv2.GaussianBlur(difference, (0, 0), max(.7, 1.3 * scale))
    changed = np.uint8(context & (difference > .54))
    changed = cv2.morphologyEx(changed, cv2.MORPH_CLOSE, np.ones((5, 5), np.uint8))
    height, width = gray.shape
    _, labels, components, _ = cv2.connectedComponentsWithStats(changed, connectivity=8)
    mask = np.zeros_like(gray)
    for index, (x, y, w, h, area) in enumerate(components[1:], 1):
        if not (6 <= area <= height * width * .002 and w <= width * .12 and h <= height * .13):
            continue
        if area < .13 * w * h or y + h / 2 > height * .78:
            continue
        patch = mask[y:y + h, x:x + w]
        patch[labels[y:y + h, x:x + w] == index] = 255
    # Include both the original feature and the generator's slightly displaced silhouette.
    return cv2.dilate(mask, ellipse(13 if twilight else 25, scale)), context


def illuminated_panes(source, guide, context):
    """Find compact, warm newly emissive areas supported by real photographed framing."""
    before, after = source.astype(np.int16), guide.astype(np.int16)
    warmth = after[:, :, 0] - after[:, :, 2]
    added = warmth - (before[:, :, 0] - before[:, :, 2])
    core = (after[:, :, 0] > 128) & (warmth > 48) & (added > 31) & (after[:, :, 0] > before[:, :, 0] + 23)
    core = cv2.morphologyEx(np.uint8(core), cv2.MORPH_CLOSE, np.ones((3, 3), np.uint8))
    contours, _ = cv2.findContours(core, cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_SIMPLE)
    height, width = core.shape
    panes = np.zeros_like(core)
    for contour in contours:
        x, y, w, h = cv2.boundingRect(contour)
        area = cv2.contourArea(contour)
        if not (6 <= w <= width * .12 and 6 <= h <= height * .24 and .13 <= w / h <= 5):
            continue
        if area < .43 * w * h or context[y:y + h, x:x + w].mean() <= .15:
            continue
        hull = cv2.convexHull(contour)
        if cv2.contourArea(hull) <= 1.55 * area:
            cv2.fillConvexPoly(panes, hull, 255)
    return panes


def open_sky(source):
    """Exclude bright cool sky connected to the top edge, including narrow gaps between real branches."""
    rgb = source.astype(np.int16)
    gray = cv2.cvtColor(source, cv2.COLOR_RGB2GRAY)
    candidate = np.uint8((gray > 105) & (rgb[:, :, 2] > rgb[:, :, 0] + 3) & (rgb[:, :, 2] >= rgb[:, :, 1] - 2))
    connected = cv2.morphologyEx(candidate, cv2.MORPH_CLOSE, np.ones((5, 5), np.uint8))
    _, labels = cv2.connectedComponents(connected, connectivity=8)
    sky_labels = np.unique(labels[:max(1, source.shape[0] // 100)])
    return np.isin(labels, sky_labels[sky_labels != 0]) & (candidate > 0)


def window_light(source, guide, mask):
    """Fit incident RGB from each pane's perimeter, excluding generated objects inside the glass."""
    color = np.zeros_like(guide, dtype=np.float32)
    level = np.ones(mask.shape, np.float32)
    _, labels, components, _ = cv2.connectedComponentsWithStats(mask, connectivity=8)
    for index, (x, y, w, h, _) in enumerate(components[1:], 1):
        area = labels[y:y + h, x:x + w] == index
        distance = cv2.distanceTransform(np.pad(np.uint8(area), 1), cv2.DIST_L2, 5)[1:-1, 1:-1]
        ring = area & (distance >= 2) & (distance <= max(4, min(w, h) * .17))
        if ring.sum() < 12:
            ring = area
        yy, xx = np.mgrid[:h, :w].astype(np.float32)
        basis = np.stack((np.ones_like(xx), (xx + .5) / w - .5, (yy + .5) / h - .5), axis=2)
        samples = guide[y:y + h, x:x + w][ring].astype(np.float32)
        coordinates = basis[ring]
        coefficients = np.linalg.lstsq(coordinates, samples, rcond=None)[0]
        residuals = np.linalg.norm(samples - coordinates @ coefficients, axis=1)
        reliable = residuals <= np.percentile(residuals, 75)
        if reliable.sum() >= 8:
            coefficients = np.linalg.lstsq(coordinates[reliable], samples[reliable], rcond=None)[0]
        low, high = np.percentile(samples, [10, 90], axis=0)
        fit = np.clip(basis @ coefficients, low - 8, high + 8)
        color[y:y + h, x:x + w][area] = fit[area]
        gray = cv2.cvtColor(source[y:y + h, x:x + w], cv2.COLOR_RGB2GRAY)
        level[y:y + h, x:x + w][area] = max(8, float(np.median(gray[area])))

    # Interpolation across the feathered edge must still have a defined incident color.
    border = np.uint8((cv2.dilate(mask, np.ones((7, 7), np.uint8)) > 0) & (mask == 0))
    if border.any():
        for channel in range(3):
            color[:, :, channel] = cv2.inpaint(color[:, :, channel], border, 3, cv2.INPAINT_NS)
        level = cv2.inpaint(level, border, 3, cv2.INPAINT_NS)
    return color, level
