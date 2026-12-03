"""Queue-only U2-Net sky selection. Emit a private grayscale PNG with fractional sky coverage."""
import sys

import cv2
import numpy as np
from PIL import Image, ImageOps, PngImagePlugin


def predict(network, image):
    rgb = cv2.cvtColor(cv2.resize(image, (320, 320)), cv2.COLOR_BGR2RGB)
    rgb = rgb.astype(np.float32) / 255
    mean = np.array([0.485, 0.456, 0.406], np.float32)
    std = np.array([0.229, 0.224, 0.225], np.float32)
    network.setInput(((rgb - mean) / std).transpose(2, 0, 1)[None])
    sky = network.forward("1959")[0, 0]
    return cv2.resize(sky, (image.shape[1], image.shape[0]))


def guided_matte(rgb, prior):
    h, w = prior.shape
    grid = (max(1, w // 4), max(1, h // 4))
    guide = cv2.resize(rgb, grid, interpolation=cv2.INTER_AREA)
    p = cv2.resize(prior, grid, interpolation=cv2.INTER_AREA)
    radius = max(1, round(w * 0.04 / 4))
    kernel = (2 * radius + 1,) * 2
    average = lambda a: cv2.boxFilter(a, -1, kernel)
    weight = np.maximum(0.02, ((p - 0.5) * 2) ** 2)
    support = average(weight)
    expectation = lambda a: average(weight * a) / support
    mean_i = np.stack([expectation(guide[..., i]) for i in range(3)], -1)
    mean_p = expectation(p)
    covariance = np.empty(p.shape + (3, 3), np.float32)
    residual = np.empty(p.shape + (3,), np.float32)
    for i in range(3):
        residual[..., i] = expectation(guide[..., i] * p) - mean_i[..., i] * mean_p
        for j in range(i, 3):
            cov = expectation(guide[..., i] * guide[..., j]) - mean_i[..., i] * mean_i[..., j]
            covariance[..., i, j] = covariance[..., j, i] = cov + (0.0004 if i == j else 0)
    slope = np.linalg.solve(covariance, residual[..., None])[..., 0]
    bias = mean_p - np.sum(slope * mean_i, axis=-1)
    local_slope = cv2.resize(average(slope), (w, h))
    local_bias = cv2.resize(average(bias), (w, h))
    return np.clip(np.sum(local_slope * rgb, axis=-1) + local_bias, 0, 1)


def trim_foreground(rgb, matte):
    radius = max(9, round(rgb.shape[1] * 0.027))
    kernel = (2 * radius + 1,) * 2
    def local_color(weight):
        support = cv2.boxFilter(weight, -1, kernel)
        color = cv2.boxFilter(rgb * weight[..., None], -1, kernel)
        return color / np.maximum(support[..., None], 1e-6), support
    sky, sky_support = local_color(matte ** 8)
    foreground, fg_support = local_color((1 - matte) ** 8)
    direction = sky - foreground
    contrast = np.sum(direction * direction, axis=-1)
    alpha = np.sum((rgb - foreground) * direction, axis=-1) / np.maximum(contrast, 1e-5)
    weight = np.clip(np.minimum(sky_support, fg_support) / 0.06, 0, 1)
    weight *= np.clip((contrast - 0.02) / 0.08, 0, 1)
    return np.minimum(matte, matte + (np.clip(alpha, 0, 1) - matte) * weight)


def preserve_twigs(image, matte):
    h, w = matte.shape
    luma = cv2.cvtColor(image, cv2.COLOR_BGR2GRAY).astype(np.float32)
    r = max(2, round(w / 320))
    diag = round(r * 0.7)
    pad = np.pad(luma, r, mode="edge")
    brighter = luma.copy()
    for dx, dy in [(0, r), (r, 0), (diag, diag), (-diag, diag)]:
        left = pad[r+dy:r+dy+h, r+dx:r+dx+w]
        right = pad[r-dy:r-dy+h, r-dx:r-dx+w]
        np.maximum(brighter, np.minimum(left, right), out=brighter)
    length = max(9, round(w * 0.027))
    support = 1 - cv2.erode(matte, np.ones((length, length), np.uint8))
    stroke = np.clip((brighter - luma - 12) / 38, 0, 1) * np.minimum(support * 2, 1)
    return (np.minimum(matte, 1 - stroke) + matte) * 0.5


def sky_matte(image, network):
    prior = predict(network, image)
    rgb = image.astype(np.float32) / 255
    guided = guided_matte(rgb, prior)
    conservative = trim_foreground(rgb, guided)
    matte = preserve_twigs(image, conservative)
    # Refinement around branches must not extrapolate sky color into reflective glass or siding.
    radius = max(2, round(max(prior.shape) / 200))
    nearby_sky = cv2.dilate(prior, np.ones((2 * radius + 1,) * 2, np.uint8))
    matte *= np.clip((nearby_sky - 0.12) / 0.35, 0, 1)
    return np.rint(255 * matte).astype(np.uint8)



SKY_MATTE_VERSION = "1"


def guided_native_tile(rgb, base, radius):
    """Fit the web matte to native luminance and blue/red contrast around transitions."""
    luma = cv2.cvtColor(rgb, cv2.COLOR_RGB2GRAY).astype(np.float32) / 255
    chroma = (rgb[..., 2].astype(np.float32) - rgb[..., 0]) / 255
    matte = base.astype(np.float32) / 255
    kernel = (2 * radius + 1,) * 2

    def average(array):
        return cv2.boxFilter(array, -1, kernel)

    mean_matte, mean_luma, mean_chroma = map(average, (matte, luma, chroma))
    var_luma = average(luma * luma) - mean_luma ** 2 + .0015
    var_chroma = average(chroma * chroma) - mean_chroma ** 2 + .0015
    cov = average(luma * chroma) - mean_luma * mean_chroma
    target_luma = average(matte * luma) - mean_matte * mean_luma
    target_chroma = average(matte * chroma) - mean_matte * mean_chroma
    determinant = np.maximum(var_luma * var_chroma - cov ** 2, 1e-8)
    slope_luma = (var_chroma * target_luma - cov * target_chroma) / determinant
    slope_chroma = (var_luma * target_chroma - cov * target_luma) / determinant
    bias = mean_matte - slope_luma * mean_luma - slope_chroma * mean_chroma
    prediction = average(slope_luma) * luma + average(slope_chroma) * chroma + average(bias)
    window = np.ones((4 * radius + 1,) * 2, np.uint8)
    boundary = np.clip((cv2.dilate(matte, window) - .08) * 5, 0, 1)
    boundary *= np.clip((.95 - cv2.erode(matte, window)) * 5, 0, 1)
    guided = np.clip(matte + (prediction - matte) * boundary, 0, 1)
    # A black area of the selection remains byte-exact in the composited photograph.
    guided[base == 0] = 0
    return np.rint(guided * 255).astype(np.uint8)


def native_matte(source, mask):
    if source.size == mask.size:
        return mask.copy()
    base = mask.resize(source.size, Image.Resampling.BILINEAR)
    if max(source.size) <= max(mask.size):
        return base
    result = base.copy()
    radius = max(3, round(max(source.size) / 550))
    padding = 2 * radius + 1
    tile_size = 768
    for y in range(0, source.height, tile_size):
        for x in range(0, source.width, tile_size):
            right, bottom = min(x + tile_size, source.width), min(y + tile_size, source.height)
            bounds = (max(0, x-padding), max(0, y-padding),
                      min(source.width, right+padding), min(source.height, bottom+padding))
            tile = np.asarray(base.crop(bounds))
            if tile.min() > 250 or tile.max() < 5:
                continue
            guided = guided_native_tile(np.asarray(source.crop(bounds)), tile, radius)
            central = guided[y-bounds[1]:bottom-bounds[1], x-bounds[0]:right-bounds[0]]
            result.paste(Image.fromarray(central), (x, y))
    return result


def main(model, source, output):
    cv2.setNumThreads(2)
    with Image.open(source) as photo:
        if photo.format != "JPEG" or max(photo.size) > 1600 or min(photo.size) < 24:
            raise ValueError("Invalid selection image dimensions or format.")
        image = cv2.cvtColor(np.asarray(ImageOps.exif_transpose(photo).convert("RGB")), cv2.COLOR_RGB2BGR)
    network = cv2.dnn.readNetFromONNX(model)
    mask = sky_matte(image, network)
    if np.count_nonzero(mask > 166) < max(8, mask.size * .0007):
        print("no-sky")
        return 2
    metadata = PngImagePlugin.PngInfo()
    metadata.add_text("lightbox_sky_matte", SKY_MATTE_VERSION)
    Image.fromarray(mask).save(output, format="PNG", pnginfo=metadata, compress_level=4)
    return 0


if __name__ == "__main__":
    sys.exit(main(*sys.argv[1:]))
