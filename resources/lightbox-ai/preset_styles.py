"""Finishing choices applied to an approved, registered property edit."""
import numpy as np
from PIL import Image


# L*, a*, b*: warmer turf retains more yellow; emerald favors cooler, darker blades.
# Scale the guide's measured change before shifting it. The caller applies the turf mask.
GRASS = {
    "spring": ((.92, .94, .93), (3.2, 1.0, 3.0)),
    "deep": ((1.03, 1.08, .96), (-4.5, -1.4, -4.0)),
    "sunlit": ((.84, .86, .89), (6.0, 2.5, 6.0)),
}

# Midtone lift (positive) or density (negative), saturation, warm and ambient RGB shifts.
# Values are sRGB-channel fractions. The highlight shoulder below protects white paint
# and bright skies; warm windows in a blue-hour shot retain their original light.
TWILIGHT = {
    "blue-hour": (-.015, 1.02, (0, .005, .002), (-.053, .008, .077)),
    "rose": (.024, .95, (.048, -.010, .004), (.086, -.011, .029)),
    "indigo": (-.091, .94, (.023, .005, -.006), (-.015, -.043, .074)),
}
GOLDEN = {
    "honey": (.007, 1.04, (.065, .009, -.053), (.002, .002, 0)),
    "peach": (.024, .96, (.075, -.008, .020), (.003, 0, .002)),
    "soft": (.054, .79, (-.030, .000, .043), (.004, .006, .010)),
}


def finish_lighting(photo, grade, protect_paint=False):
    """Grade the spatial lighting in place; keep full-resolution RGB allocations strip-sized."""
    exposure, saturation, warm_shift, ambient_shift = grade
    warm_shift, ambient_shift = np.float32(warm_shift), np.float32(ambient_shift)
    for top in range(0, photo.height, 160):
        box = (0, top, photo.width, min(photo.height, top + 160))
        rgb = np.asarray(photo.crop(box), dtype=np.float32) / 255
        luminance = rgb @ np.float32([.2126, .7152, .0722])
        # Strongest through midtones; endpoints stay anchored at black and white.
        headroom = (4 * luminance * (1 - luminance))[..., None]
        warmth = np.clip((rgb[..., 0] - rgb[..., 2] + .012) / .21, 0, 1)
        warmth *= np.clip((luminance - .055) / .18, 0, 1)
        if protect_paint:
            # Cream paint in shadow is mildly warm already. Concentrate the new
            # colour on the stronger chroma of direct window light and lit wood.
            warmth *= np.clip((rgb.max(axis=2) - rgb.min(axis=2) - .080) / .19, 0, 1)
        illum = ambient_shift + warmth[..., None] * (warm_shift - ambient_shift)
        light = luminance[..., None]
        rgb += headroom * (exposure + illum + (saturation - 1) * (rgb - light))
        pixels = np.uint8(np.rint(np.clip(rgb, 0, 1) * 255))
        photo.paste(Image.fromarray(pixels), box)
    return photo
