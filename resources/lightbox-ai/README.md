# Lightbox photo composition

The queue worker calls `EditComposite::regions` for registered source-space polygons and `EditComposite::lighting` for Golden Hour interiors. Both return RGB PNGs at the oriented source dimensions. Polygons contain normalized `[x, y]` vertices, with the origin at the top left. Overlapping polygons are combined.

Install Python 3 with NumPy, Pillow and OpenCV with SIFT on the queue worker. The service uses `lightbox-ai.composite_python` when configured, then the existing `iguide-lab.staging_support_python_path` setting (`IGUIDE_LAB_STAGING_SUPPORT_PYTHON`), then the local Python executable. There are no model downloads or network requests. Temporary files are private to the process and removed after composition. The production staging-support Python already supplies these packages.

The worker estimates framing from corresponding image features. For selected-area edits it measures features outside those areas, rejects untrustworthy registration or an off-canvas selection, and blends inward only. The result retains the decoded source RGB values at every unselected pixel.

Green grass uses `EditComposite::grass` with normalized lawn polygons or an opaque grayscale PNG from segmentation. Polygons take precedence. A reduced-resolution mask must cover the same uncropped source frame and is restored using nearest-neighbor sampling. Automatic work requires a localized, confident lawn selection and a measurably greener registered guide. The worker estimates broad color and exposure changes on confirmed turf and applies them to the original photographed blades, attenuating leaves and debris. It preserves source pixels outside the selection and requests a new selection when support is uncertain.

For interior lighting, the worker registers the guide to the original, estimates a smooth, bounded exposure and color change in linear light, and applies it to the source at its original resolution. Texture stays tied to the source photograph. The automatic procedure does not identify plaques, classify window contents, or perform the targeted restorations made during manual review.
