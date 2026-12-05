"""Refine already-grounded clutter boxes in small crops. JPEG arrives on stdin."""
import json
import sys

import cv2
import numpy as np


def trace(image, box):
    height, width = image.shape[:2]
    top, left, bottom, right = np.rint(np.array(box) * [height, width, height, width] / 1000).astype(int)
    w, h = right - left, bottom - top
    if min(w, h) < 5:
        return None
    padx, pady = max(3, round(.15 * w)), max(3, round(.10 * h))
    x, y = max(0, left - padx), max(0, top - pady)
    crop = image[y:min(height, bottom + pady + 1), x:min(width, right + padx + 1)]
    scale = min(1, 640 / max(crop.shape[:2]))
    ch, cw = crop.shape[:2]
    if scale < 1:
        crop = cv2.resize(crop, (max(1, round(cw * scale)), max(1, round(ch * scale))), interpolation=cv2.INTER_AREA)
    sy, sx = crop.shape[0] / ch, crop.shape[1] / cw
    l, t, r, b = round((left-x)*sx), round((top-y)*sy), round((right-x)*sx), round((bottom-y)*sy)
    mask = np.zeros(crop.shape[:2], np.uint8)
    mask[t:b+1, l:r+1] = cv2.GC_PR_FGD
    if not np.any(mask == 0):
        return None
    cv2.setRNGSeed(12)
    cv2.grabCut(crop, mask, None, np.zeros((1, 65)), np.zeros((1, 65)), 4, cv2.GC_INIT_WITH_MASK)
    foreground = mask % 2
    contours, _ = cv2.findContours(foreground, cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_SIMPLE)
    if not contours:
        return None
    edge = max(contours, key=cv2.contourArea)
    area = cv2.contourArea(edge)
    _, _, ew, eh = cv2.boundingRect(edge)
    # Reject disconnected flecks, a filled-in rectangle, or only a small fragment of the object.
    if (not .18 <= area / (max(1, r-l) * max(1, b-t)) <= .97 or area < .65 * cv2.countNonZero(foreground)
            or ew < .75*(r-l) or eh < .75*(b-t)):
        return None
    perimeter = cv2.arcLength(edge, True)
    for fraction in (.002, .003, .005, .008, .012):
        points = cv2.approxPolyDP(edge, max(1., fraction * perimeter), True).reshape(-1, 2)
        if 3 <= len(points) <= 24:
            return [[round((py/sy+y)*1000/height), round((px/sx+x)*1000/width)] for px, py in points]
    return None


if __name__ == '__main__':
    boxes = json.loads(sys.argv[1])
    if not isinstance(boxes, list) or not 1 <= len(boxes) <= 16:
        sys.exit(1)
    photo = cv2.imdecode(np.frombuffer(sys.stdin.buffer.read(5_000_001), dtype=np.uint8), cv2.IMREAD_COLOR)
    if photo is None or max(photo.shape[:2]) > 1600:
        sys.exit(1)
    cv2.setNumThreads(1)
    print(json.dumps([trace(photo, box) for box in boxes]))
