import sys
import unittest
import tempfile
from pathlib import Path

import cv2
import numpy as np
from PIL import Image

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "resources" / "lightbox-ai"))
from composite import compose_regions, lawn_selection


class LightboxRegionBoundariesTest(unittest.TestCase):
    def test_sky_mask_preserves_tree_cutouts_and_unions_overlapping_manual_regions_once(self):
        source = Image.new("RGB", (200, 160), (33, 80, 40))
        guide = Image.new("RGB", source.size, (92, 180, 250))
        original = np.zeros((80, 100), np.uint8)
        original[:35, :] = 255
        original[4:29, 36:43] = 0
        regions = [[[.05, .32], [.38, .32], [.38, .6], [.05, .6]],
                   [[.25, .46], [.56, .46], [.56, .68], [.25, .68]]]
        with tempfile.TemporaryDirectory() as scratch:
            file = Path(scratch) / "selection.png"
            Image.fromarray(original).save(file)
            mask = lawn_selection(source.size, regions, file)
        result = np.asarray(compose_regions(source, guide, np.eye(3), regions, mask))
        np.testing.assert_array_equal(result[20, 78], (33, 80, 40))
        np.testing.assert_array_equal(result[20, 60], (92, 180, 250))
        np.testing.assert_array_equal(result[82, 62], (92, 180, 250))
        np.testing.assert_array_equal(np.any(result != np.asarray(source), axis=2), np.asarray(mask) > 0)

    def test_sloped_polygon_edges_stay_inside_the_mask_across_strip_boundaries(self):
        width, height = 820, 770
        source = Image.new("RGB", (width, height), (40, 72, 36))
        donor = Image.new("RGB", (width, height), (190, 130, 82))
        regions = [
            [[.17, .06], [.33, .15], [.77, .91], [.05, .72]],
            [[.08, .26], [.75, .14], [.60, .90]],
        ]
        expected = np.zeros((height, width), np.uint8)
        for region in regions:
            contour = np.rint(np.asarray(region) * [width - 1, height - 1]).astype(np.int32)
            cv2.fillPoly(expected, [contour], 255)

        result = compose_regions(source, donor, np.eye(3), regions)
        changed = np.any(np.asarray(result) != np.asarray(source), axis=2)
        np.testing.assert_array_equal(changed, expected > 0)


if __name__ == "__main__":
    unittest.main()
