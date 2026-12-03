# Lightbox photo composition

Enable the lightbox on a configured installation with `LIGHTBOX_AI_ENABLED=true`. The seven presets use individual `LIGHTBOX_AI_<PRESET>_ENABLED` switches and share the Studio queue. Install the four approved visual references using `php artisan lightbox-ai:install-references --twilight=<photo> --golden-interior=<photo> --golden-exterior=<photo> --green-grass=<grass-crop>`. The command verifies their fingerprints before storing them on the private enhancement disk. After environment changes, refresh Laravel's configuration cache and restart the queue workers.

Automatic grass selection uses the existing fal SAM 3.1 transport. Only high-confidence lawn segments proceed to the Flare color edit. If the lawn is ambiguous, the user can mark it in the lightbox and preview it with a new request. A manual selection skips segmentation.

### Provisioning or restoring automatic sky selection

Run `bash scripts/deploy/install-lightbox-sky-model.sh` from the backend checkout as the deployment account on each host running the lightbox worker. The installer fetches the pinned U²-Net model, verifies its SHA-256, and atomically installs the weights and upstream MIT notice under `/var/www/backend/storage/app/private/lightbox-models/`. Keep that directory on persistent private storage. The deployment account owns it, and the `www-data` group can read it.

To restore offline, run `bash scripts/deploy/install-lightbox-sky-model.sh --source /path/to/backup/skyseg.onnx`. The installer applies the same verification and reuses an existing verified copy. To move it, set `LIGHTBOX_AI_SKY_MODEL_PATH` to the new absolute ONNX filename for both the installer shell and Laravel, then refresh the configuration cache and restart the lightbox workers. Use a dedicated model directory that the deployment account can create, or one it owns with group `www-data` and mode `2750`. The worker loads the model with the configured media Python interpreter and OpenCV DNN.

The queue worker calls `EditComposite::regions` for registered source-space polygons and `EditComposite::lighting` for Golden Hour interiors. Both return RGB PNGs at the oriented source dimensions. Polygons contain normalized `[x, y]` vertices, with the origin at the top left. Overlapping polygons are combined.

Install Python 3 with NumPy, Pillow and OpenCV with SIFT on the queue worker. The service uses `lightbox-ai.composite_python` when configured, then the existing `iguide-lab.staging_support_python_path` setting (`IGUIDE_LAB_STAGING_SUPPORT_PYTHON`), then the local Python executable. There are no model downloads or network requests. Temporary files are private to the process and removed after composition. The production staging-support Python already supplies these packages.

Set `LIGHTBOX_AI_COMPOSITE_PYTHON` to a Python executable or its virtual-environment link when the worker needs a dedicated interpreter. The compositor invokes it with `-B` to protect the deployed source fingerprint.

The worker estimates framing from corresponding image features. For selected-area edits it measures features outside those areas, rejects untrustworthy registration or an off-canvas selection, and blends inward only. The result retains the decoded source RGB values at every unselected pixel.

Green grass uses `EditComposite::grass` with normalized lawn polygons or an opaque grayscale PNG from segmentation. Polygons take precedence. A reduced-resolution mask must cover the same uncropped source frame and is restored using nearest-neighbor sampling. Automatic work requires a localized, confident lawn selection and a measurably greener registered guide. The worker estimates broad color and exposure changes on confirmed turf and applies them to the original photographed blades, attenuating leaves and debris. It preserves source pixels outside the selection and requests a new selection when support is uncertain.

For interior lighting, the worker registers the guide to the original, estimates a smooth, bounded exposure and color change in linear light, and applies it to the source at its original resolution. Texture stays tied to the source photograph. The automatic procedure does not identify plaques, classify window contents, or perform the targeted restorations made during manual review.
